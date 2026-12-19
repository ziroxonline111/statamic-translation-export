<script setup>
import { computed, ref } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Alert, Badge, Button, Checkbox, Description, Header, Heading, Panel } from '@statamic/cms/ui';
import { http } from '../http.js';
import { formatTime, markClasses } from '../format.js';

const props = defineProps({
    maxUploadKb: { type: Number, default: 10240 },
    multisite: { type: Boolean, default: true },
    urls: { type: Object, required: true },
});

const file = ref(null);
const dragging = ref(false);
const uploading = ref(false);
const applying = ref(false);
const error = ref(null);
const preview = ref(null);
const chosen = ref({});
const open = ref({});
const result = ref(null);
const input = ref(null);

const fields = computed(() => (preview.value?.entries ?? []).flatMap((entry) => entry.fields.map((field) => ({ entry, field }))));
const chosenKeys = computed(() => Object.keys(chosen.value).filter((key) => chosen.value[key]));
const changedCount = computed(() => fields.value.filter(({ field }) => field.changed).length);
const changedEntries = computed(() => (preview.value?.entries ?? []).filter((entry) => entry.fields.some((field) => field.changed)).length);

function changeSummary() {
    const count = changedCount.value;
    const total = preview.value.entries.length;
    const fieldsText = count === 1 ? __('1 field would change') : __(':count fields would change', { count });

    if (!count) {
        return `${fieldsText}.`;
    }

    if (changedEntries.value === total) {
        return `${fieldsText}, ${total === 1 ? __('in 1 entry') : __('in :count entries', { count: total })}.`;
    }

    return `${fieldsText}, ${__('in :changed of the :count entries in the file', { changed: changedEntries.value, count: total })}.`;
}

function pick(event) {
    file.value = event.target.files?.[0] ?? null;
    error.value = null;
}

function drop(event) {
    dragging.value = false;
    file.value = event.dataTransfer?.files?.[0] ?? null;
    error.value = null;
}

async function upload() {
    if (!file.value) return;
    uploading.value = true;
    error.value = null;
    preview.value = null;
    result.value = null;
    try {
        const form = new FormData();
        form.append('file', file.value);
        const response = await http().post(props.urls.preview, form);
        preview.value = response.data;
        chosen.value = Object.fromEntries(fields.value.filter(({ field }) => field.selectable).map(({ field }) => [field.key, field.selected]));
    } catch (e) {
        error.value = e.response?.data?.errors?.file?.[0] ?? e.response?.data?.message ?? __('Something went wrong. Please try again.');
    } finally {
        uploading.value = false;
    }
}

async function apply() {
    applying.value = true;
    error.value = null;
    try {
        const response = await http().post(preview.value.applyUrl, { fields: chosenKeys.value });
        result.value = response.data;
        preview.value = null;
        file.value = null;
        if (input.value) input.value.value = '';
        Statamic.$toast.success(__('Translation imported'));
    } catch (e) {
        error.value = e.response?.data?.errors?.fields?.[0] ?? e.response?.data?.errors?.file?.[0] ?? e.response?.data?.message ?? __('Something went wrong. Please try again.');
    } finally {
        applying.value = false;
    }
}

function reset() {
    preview.value = null;
    result.value = null;
    file.value = null;
    error.value = null;
    if (input.value) input.value.value = '';
}

function targetBadge(entry) {
    if (entry.target === 'new' && entry.saveAs === 'published') return { text: __('New :site version, published', { site: preview.value.site.name }), color: 'sky' };
    if (entry.target === 'new') return { text: __('New :site version, saved as a draft', { site: preview.value.site.name }), color: 'sky' };
    if (entry.saveAs === 'working-copy') return { text: __('Published, saved as a working copy'), color: 'amber' };
    if (entry.target === 'draft') return { text: __('Draft'), color: 'default' };
    if (entry.target === 'published') return { text: __('Published'), color: 'green' };
    return null;
}

function fieldBadge(field) {
    if (field.changed) return { text: __('Changes'), color: 'amber' };
    if (field.segments.length && field.segments.every((s) => s.state === 'unchanged')) return { text: __('Already up to date'), color: 'green' };
    return { text: __('Nothing to import'), color: 'default' };
}

const stateLabels = {
    changed: () => __('New text'),
    unchanged: () => __('Same as now'),
    empty: () => __('Not translated in the file'),
    missing: () => __('Missing from the file'),
};

function shown(field) {
    return open.value[field.key] ? field.segments : field.segments.filter((s) => s.state !== 'unchanged');
}

function hiddenCount(field) {
    return field.segments.length - shown(field).length;
}

function currentLabel(field) {
    if (field.current === 'inherited') return __('Now in :site (from the origin)', { site: preview.value.site.name });
    return __('Now in :site', { site: preview.value.site.name });
}

const kb = computed(() => (props.maxUploadKb >= 1024 ? `${Math.round(props.maxUploadKb / 1024)} MB` : `${props.maxUploadKb} KB`));
</script>

<template>
    <Head :title="__('Import translation')" />

    <div class="max-w-page mx-auto pb-12" data-max-width-wrapper>
        <Header :title="__('Import translation')" icon="dictionary-language-book">
            <Button :href="urls.jobs" icon="arrow-left" :text="__('All exports')" />
        </Header>

        <Description
            class="-mt-4 mb-6"
            :text="__('Upload a translated file that was exported here. You see every change before anything is saved.')"
        />

        <Alert
            v-if="!multisite"
            variant="warning"
            class="mb-6"
            :heading="__('This site has only one language')"
            :text="__('Translation Export works between the sites of a Statamic multisite install, which needs Statamic Pro.')"
        />

        <Alert v-if="result" variant="success" class="mb-6" data-kte="import-result">
            <Heading :text="__('Translation imported into :site', { site: result.site })" />
            <p class="mt-1 text-sm">
                {{ __('Saved :fields in :entries.', { fields: result.fields === 1 ? __('1 field') : __(':count fields', { count: result.fields }), entries: result.entries === 1 ? __('1 entry') : __(':count entries', { count: result.entries }) }) }}
                <template v-if="result.created - result.published">{{ result.created - result.published === 1 ? __('1 new localization was created as a draft.') : __(':count new localizations were created as drafts.', { count: result.created - result.published }) }}</template>
                <template v-if="result.published">{{ result.published === 1 ? __('1 new localization was created and published.') : __(':count new localizations were created and published.', { count: result.published }) }}</template>
                <template v-if="result.workingCopies">{{ result.workingCopies === 1 ? __('1 entry was saved as a working copy, for someone who may publish it.') : __(':count entries were saved as working copies, for someone who may publish them.', { count: result.workingCopies }) }}</template>
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <Button :href="result.jobs" :text="__('See all exports')" />
                <Button :text="__('Import another file')" @click="reset" />
            </div>
        </Alert>

        <Panel v-if="!preview" :heading="__('Translated file')">
            <div class="p-4">
                <label
                    class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border-2 border-dashed px-6 py-10 text-center transition"
                    :class="dragging ? 'border-blue-500 bg-blue-50 dark:bg-blue-950' : 'border-gray-300 dark:border-gray-700'"
                    @dragover.prevent="dragging = true"
                    @dragleave.prevent="dragging = false"
                    @drop.prevent="drop"
                >
                    <span class="text-sm font-medium">{{ file ? file.name : __('Choose an XLIFF (.xlf) or CSV file, or drop it here') }}</span>
                    <span class="text-xs text-gray-600 dark:text-gray-400">{{ __('One language per file, up to :size. Unzip a zip file first.', { size: kb }) }}</span>
                    <input ref="input" type="file" accept=".xlf,.xliff,.xml,.csv" class="sr-only" data-kte="file" @change="pick" />
                </label>
                <Alert v-if="error" variant="error" class="mt-4" :text="error" data-kte="error" />
                <div class="mt-4">
                    <Button variant="primary" data-kte="preview" :disabled="!file" :loading="uploading" :text="__('Show preview')" @click="upload" />
                </div>
            </div>
        </Panel>

        <template v-if="preview">
            <Panel :heading="__('Preview')" data-kte="preview-summary">
                <div class="space-y-1 p-4 text-sm">
                    <p>
                        <span class="font-medium">{{ preview.file }}</span>:
                        {{ __(':format export from :source, made :date', { format: preview.job.format, source: preview.job.source, date: formatTime(preview.job.createdAt) }) }}
                    </p>
                    <p>
                        {{ __('Into :site:', { site: preview.site.name }) }}
                        {{ changeSummary() }}
                        {{ __('Nothing is saved until you apply.') }}
                    </p>
                </div>
            </Panel>

            <Alert v-if="preview.totals.outdated" variant="warning" class="mt-4" :text="__('Some fields changed in the source after the export. They are not ticked: tick them to import the translation of the earlier text anyway.')" />
            <Alert v-if="preview.totals.workingCopies" variant="warning" class="mt-4" data-kte="working-copies" :text="preview.totals.workingCopies === 1 ? __('1 published entry will be saved as a working copy, because you may not publish it. Its published text stays as it is.') : __(':count published entries will be saved as working copies, because you may not publish them. Their published text stays as it is.', { count: preview.totals.workingCopies })" />
            <Alert v-if="preview.totals.flagged" variant="warning" class="mt-4" data-kte="flagged" :text="__('Some translations add HTML or a link that the source text does not have. Those fields are not ticked: check them before you import them.')" />
            <Alert v-if="preview.unknown" variant="warning" class="mt-4" :text="__(':count texts in the file are not part of this export and are left out.', { count: preview.unknown })" />
            <Alert v-if="preview.duplicates" variant="warning" class="mt-4" :text="__(':count texts appear more than once in the file. The first of each is used.', { count: preview.duplicates })" />

            <div class="mt-6 space-y-6">
                <Panel v-for="entry in preview.entries" :key="entry.id" :heading="entry.title ?? __('Hidden entry')" :data-entry="entry.id">
                    <template #header-actions>
                        <div class="flex flex-wrap items-center justify-end gap-2">
                            <Badge v-if="targetBadge(entry)" size="sm" :color="targetBadge(entry).color" :text="targetBadge(entry).text" />
                            <Button v-if="entry.editUrl && entry.exists" size="xs" variant="subtle" :href="entry.editUrl" :text="__('Open entry')" />
                        </div>
                    </template>

                    <Alert v-if="entry.problem" variant="error" class="m-4" :text="entry.problem" data-kte="entry-problem" />
                    <Alert v-if="entry.notice" variant="warning" class="m-4" :text="entry.notice" data-kte="entry-notice" />

                    <ul class="divide-y divide-gray-200 dark:divide-gray-800">
                        <li v-for="field in entry.fields" :key="field.key" class="px-4 py-4" :data-field="field.key">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <Checkbox
                                    v-if="field.selectable"
                                    :label="field.label"
                                    :model-value="!!chosen[field.key]"
                                    @update:model-value="chosen = { ...chosen, [field.key]: $event }"
                                />
                                <span v-else class="font-medium">{{ field.label }}</span>
                                <Badge size="sm" :color="fieldBadge(field).color" :text="fieldBadge(field).text" />
                                <Badge v-if="field.outdated" size="sm" color="red" :text="__('Source changed since export')" />
                                <button
                                    v-if="hiddenCount(field) || open[field.key]"
                                    type="button"
                                    class="ms-auto text-sm text-blue-600 hover:underline dark:text-blue-400"
                                    @click="open = { ...open, [field.key]: !open[field.key] }"
                                >
                                    {{ open[field.key] ? __('Hide texts that stay the same') : (hiddenCount(field) === 1 ? __('Show 1 text that stays the same') : __('Show :count texts that stay the same', { count: hiddenCount(field) })) }}
                                </button>
                            </div>

                            <ul v-if="field.warnings.length" class="mt-2 space-y-1 text-sm text-amber-800 dark:text-amber-300">
                                <li v-for="warning in field.warnings" :key="warning">{{ warning }}</li>
                            </ul>

                            <ul v-if="shown(field).length" class="mt-3 space-y-3">
                                <li v-for="segment in shown(field)" :key="segment.id" class="rounded-md border border-gray-200 p-3 dark:border-gray-800" :data-state="segment.state">
                                    <div class="mb-1.5 flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                        <span v-if="segment.label !== field.label">{{ segment.label }}</span>
                                        <Badge size="sm" :color="segment.state === 'changed' ? 'amber' : 'default'" :text="stateLabels[segment.state]()" />
                                        <Badge v-if="segment.source === 'changed'" size="sm" color="red" :text="__('Source text changed')" />
                                        <Badge v-if="segment.source === 'gone'" size="sm" color="red" :text="__('No longer in the source')" />
                                    </div>
                                    <div class="grid gap-3 text-sm md:grid-cols-2">
                                        <div class="min-w-0 break-words whitespace-pre-wrap text-gray-600 dark:text-gray-400">
                                            <span class="mb-0.5 block text-xs font-medium text-gray-500">{{ currentLabel(field) }}</span>
                                            <template v-if="segment.current">
                                                <template v-for="(run, i) in segment.current" :key="i"><br v-if="run.br" /><span v-else :class="markClasses(run.m)">{{ run.t }}</span></template>
                                            </template>
                                            <span v-else class="italic text-gray-400">{{ entry.problem ? __('Not shown') : entry.target === 'new' ? __('Not translated yet') : __('Empty') }}</span>
                                        </div>
                                        <div class="min-w-0 break-words whitespace-pre-wrap">
                                            <span class="mb-0.5 block text-xs font-medium text-gray-500">{{ __('From the file') }}</span>
                                            <template v-if="segment.incoming && segment.state !== 'empty'">
                                                <template v-for="(run, i) in segment.incoming" :key="i"><br v-if="run.br" /><span v-else :class="markClasses(run.m)">{{ run.t }}</span></template>
                                            </template>
                                            <span v-else class="italic text-gray-400">{{ stateLabels[segment.state]() }}</span>
                                        </div>
                                    </div>
                                    <ul v-if="segment.problems.length" class="mt-2 space-y-0.5 text-xs text-amber-800 dark:text-amber-300">
                                        <li v-for="problem in segment.problems" :key="problem">{{ problem }}</li>
                                    </ul>
                                </li>
                            </ul>

                        </li>
                    </ul>
                </Panel>
            </div>

            <Alert v-if="error" variant="error" class="mt-6" :text="error" data-kte="error" />

            <div class="sticky bottom-0 z-10 mt-6 flex flex-wrap items-center gap-3 border-t border-gray-200 bg-white/95 py-3 backdrop-blur dark:border-gray-800 dark:bg-gray-900/95">
                <Button
                    variant="primary"
                    data-kte="apply"
                    :loading="applying"
                    :disabled="!chosenKeys.length"
                    :text="chosenKeys.length === 1 ? __('Apply 1 field') : __('Apply :count fields', { count: chosenKeys.length })"
                    @click="apply"
                />
                <Button :text="__('Cancel')" @click="reset" />
                <span class="text-sm text-gray-600 dark:text-gray-400">{{ __('Only the ticked fields are written, into :site only.', { site: preview.site.name }) }}</span>
            </div>
        </template>
    </div>
</template>
