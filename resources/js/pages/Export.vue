<script setup>
import { computed, ref, watch } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Alert, Badge, Button, Checkbox, Description, Header, Heading, Input, Panel, Radio, RadioGroup, Select } from '@statamic/cms/ui';
import { http } from '../http.js';

const props = defineProps({
    sites: { type: Array, default: () => [] },
    collections: { type: Array, default: () => [] },
    multisite: { type: Boolean, default: true },
    pro: { type: Boolean, default: true },
    urls: { type: Object, required: true },
});

const source = ref(props.sites[0]?.handle ?? null);
const targets = ref([]);
const collection = ref(props.collections[0]?.handle ?? null);
const format = ref('xliff');
const search = ref('');

const entries = ref([]);
const loading = ref(false);
const selected = ref({}); // id => { title, collection }
const exporting = ref(false);
const error = ref(null);
const errors = ref({});
const result = ref(null);

const siteName = (handle) => props.sites.find((site) => site.handle === handle)?.name ?? handle;
const sourceOptions = computed(() => props.sites.map((site) => ({ label: site.name, value: site.handle })));
const collectionOptions = computed(() => props.collections.map((c) => ({ label: c.title, value: c.handle })));
const currentCollection = computed(() => props.collections.find((c) => c.handle === collection.value));
const targetSites = computed(() => props.sites.filter((site) => site.handle !== source.value));

const visible = computed(() => {
    const term = search.value.trim().toLowerCase();
    return term ? entries.value.filter((entry) => entry.title.toLowerCase().includes(term)) : entries.value;
});
const selectedIds = computed(() => Object.keys(selected.value));
const allVisibleSelected = computed(() => visible.value.length > 0 && visible.value.every((entry) => selected.value[entry.id]));
const someVisibleSelected = computed(() => visible.value.some((entry) => selected.value[entry.id]));
const selectedElsewhere = computed(() => selectedIds.value.filter((id) => selected.value[id].collection !== collection.value).length);

async function load() {
    if (!collection.value || !source.value) {
        entries.value = [];
        return;
    }
    loading.value = true;
    error.value = null;
    try {
        const response = await http().get(props.urls.entries, { params: { collection: collection.value, site: source.value } });
        entries.value = response.data.entries;
    } catch (e) {
        entries.value = [];
        error.value = e.response?.data?.message ?? __('Something went wrong. Please try again.');
    } finally {
        loading.value = false;
    }
}

watch([collection, source], load, { immediate: true });

watch(source, () => {
    // Entries belong to one site, so a new source site starts a new choice.
    selected.value = {};
    targets.value = targets.value.filter((handle) => handle !== source.value);
});

function toggle(entry, on) {
    const next = { ...selected.value };
    if (on) next[entry.id] = { title: entry.title, collection: collection.value };
    else delete next[entry.id];
    selected.value = next;
}

function toggleAll(on) {
    const next = { ...selected.value };
    visible.value.forEach((entry) => {
        if (on) next[entry.id] = { title: entry.title, collection: collection.value };
        else delete next[entry.id];
    });
    selected.value = next;
}

function toggleTarget(handle, on) {
    targets.value = on ? [...new Set([...targets.value, handle])] : targets.value.filter((t) => t !== handle);
}

function translationState(entry, handle) {
    const state = entry.sites?.[handle];
    if (state === 'published') return __(':site: translated', { site: siteName(handle) });
    if (state === 'draft') return __(':site: draft', { site: siteName(handle) });
    return __(':site: not translated', { site: siteName(handle) });
}

function unavailableIn(handle) {
    return currentCollection.value && !currentCollection.value.sites.includes(handle);
}

async function submit() {
    exporting.value = true;
    error.value = null;
    errors.value = {};
    result.value = null;
    try {
        const response = await http().post(props.urls.store, {
            source: source.value,
            targets: targets.value,
            format: format.value,
            entries: selectedIds.value,
        });
        result.value = response.data;
        window.location.href = response.data.download;
    } catch (e) {
        errors.value = e.response?.data?.errors ?? {};
        error.value = e.response?.data?.message ?? __('Something went wrong. Please try again.');
    } finally {
        exporting.value = false;
    }
}
</script>

<template>
    <Head :title="__('New export')" />

    <div class="max-w-page mx-auto pb-12" data-max-width-wrapper>
        <Header :title="__('New export')" icon="dictionary-language-book">
            <Button :href="urls.jobs" icon="arrow-left" :text="__('All exports')" />
        </Header>

        <Description
            class="-mt-4 mb-6"
            :text="__('Only fields marked localizable in the blueprint are exported: text, textarea, markdown and Bard, also inside Replicator, Grid and Group fields.')"
        />

        <Alert
            v-if="!multisite || sites.length < 2"
            variant="warning"
            class="mb-6"
            :heading="__('You need at least two sites')"
            :text="__('Translation Export works between the sites of a Statamic multisite install, which needs Statamic Pro.')"
        />

        <div class="space-y-6">
            <Panel :heading="__('1. Languages')">
                <div class="grid gap-6 p-4 md:grid-cols-2">
                    <div>
                        <label class="mb-1.5 block text-sm font-medium" for="kte-source">{{ __('Translate from') }}</label>
                        <Select id="kte-source" data-kte="source" :options="sourceOptions" :model-value="source" @update:model-value="source = $event" />
                    </div>
                    <fieldset>
                        <legend class="mb-1.5 text-sm font-medium">{{ __('Translate into') }}</legend>
                        <div class="space-y-2" data-kte="targets">
                            <Checkbox
                                v-for="site in targetSites"
                                :key="site.handle"
                                :label="site.name"
                                :value="site.handle"
                                :description="unavailableIn(site.handle) ? __('The chosen collection is not available in this site') : site.locale"
                                :model-value="targets.includes(site.handle)"
                                @update:model-value="toggleTarget(site.handle, $event)"
                            />
                        </div>
                        <p v-if="errors.targets" class="mt-2 text-sm text-red-700 dark:text-red-400">{{ errors.targets[0] }}</p>
                    </fieldset>
                </div>
            </Panel>

            <Panel :heading="__('2. Entries')">
                <div class="space-y-4 p-4">
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium" for="kte-collection">{{ __('Collection') }}</label>
                            <Select id="kte-collection" data-kte="collection" :options="collectionOptions" :model-value="collection" @update:model-value="collection = $event" />
                        </div>
                        <div>
                            <label class="mb-1.5 block text-sm font-medium" for="kte-search">{{ __('Find an entry') }}</label>
                            <Input id="kte-search" :model-value="search" icon-prepend="magnifying-glass" :placeholder="__('Title')" @update:model-value="search = $event" />
                        </div>
                    </div>

                    <p v-if="!collections.length" class="text-sm text-gray-600 dark:text-gray-400">
                        {{ __('No collection you can view is available in more than one site.') }}
                    </p>

                    <div v-else class="rounded-lg border border-gray-200 dark:border-gray-800">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 px-3 py-2 dark:border-gray-800">
                            <Checkbox
                                data-kte="all"
                                :label="__('All entries in this list (:count)', { count: visible.length })"
                                :model-value="allVisibleSelected"
                                :indeterminate="someVisibleSelected && !allVisibleSelected"
                                :disabled="!visible.length"
                                @update:model-value="toggleAll($event)"
                            />
                            <span class="text-sm text-gray-600 dark:text-gray-400" data-kte="selected-count">
                                {{ selectedIds.length === 1 ? __('1 entry chosen') : __(':count entries chosen', { count: selectedIds.length }) }}
                                <template v-if="selectedElsewhere">{{ __('(:count in other collections)', { count: selectedElsewhere }) }}</template>
                            </span>
                        </div>
                        <p v-if="loading" class="px-3 py-6 text-sm text-gray-500">{{ __('Loading…') }}</p>
                        <p v-else-if="!visible.length" class="px-3 py-6 text-sm text-gray-500">{{ __('No entries in this site.') }}</p>
                        <ul v-else class="max-h-[28rem] divide-y divide-gray-100 overflow-y-auto dark:divide-gray-800" data-kte="entries">
                            <li v-for="entry in visible" :key="entry.id" class="px-3 py-2.5" :data-entry="entry.id">
                                <Checkbox
                                    :label="entry.title"
                                    :model-value="!!selected[entry.id]"
                                    @update:model-value="toggle(entry, $event)"
                                />
                                <div class="mt-1 flex flex-wrap gap-1.5 ps-7">
                                    <Badge v-if="!entry.published" size="sm" :text="__('Draft')" />
                                    <Badge
                                        v-for="handle in targets"
                                        :key="handle"
                                        size="sm"
                                        :color="{ published: 'green', draft: 'sky' }[entry.sites?.[handle]] ?? 'default'"
                                        :text="translationState(entry, handle)"
                                    />
                                </div>
                            </li>
                        </ul>
                    </div>
                    <p v-if="errors.entries" class="text-sm text-red-700 dark:text-red-400">{{ errors.entries[0] }}</p>
                </div>
            </Panel>

            <Panel :heading="__('3. Format')">
                <div class="p-4">
                    <RadioGroup :model-value="format" data-kte="format" @update:model-value="format = $event">
                        <Radio value="xliff" :label="__('XLIFF 1.2')" :description="__('The standard exchange format of translation agencies and translation tools. Formatting is kept as inline tags.')" />
                        <Radio value="csv" :label="__('CSV')" :description="__('For a spreadsheet. One row per text, with the translation in the target column.')" />
                    </RadioGroup>
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">
                        {{ __('You get one file per language, zipped when there are several. Import each language file on its own.') }}
                    </p>
                </div>
            </Panel>

            <Alert v-if="error" variant="error" :text="error" />

            <div class="flex flex-wrap items-center gap-3">
                <Button
                    variant="primary"
                    icon="download"
                    data-kte="export"
                    :loading="exporting"
                    :disabled="!selectedIds.length || !targets.length || !source"
                    :text="selectedIds.length === 1 ? __('Export 1 entry') : __('Export :count entries', { count: selectedIds.length })"
                    @click="submit"
                />
                <span v-if="!targets.length" class="text-sm text-gray-500">{{ __('Choose at least one language to translate into.') }}</span>
            </div>

            <Panel v-if="result" :heading="__('Export ready')" data-kte="result">
                <div class="space-y-3 p-4 text-sm">
                    <p>
                        {{ __('The download starts by itself.') }}
                        <a :href="result.download" class="text-blue-600 hover:underline dark:text-blue-400">{{ __('Download :file', { file: result.file }) }}</a>
                    </p>
                    <p>
                        {{ __(':entries entries, :segments texts, :words words.', { entries: result.summary.entries, segments: result.summary.segments, words: result.summary.words.toLocaleString() }) }}
                    </p>
                    <div v-if="result.summary.skipped.length">
                        <Heading size="base" :text="__('Not exported')" />
                        <p class="mb-1 text-gray-600 dark:text-gray-400">{{ __('These localizable fields are not text, so they stay as they are in each site:') }}</p>
                        <ul class="list-disc space-y-0.5 ps-5" data-kte="skipped">
                            <li v-for="item in result.summary.skipped" :key="item.label + item.type">
                                {{ item.label }} <span class="text-gray-500">({{ item.type }}, {{ item.entries === 1 ? __('1 entry') : __(':count entries', { count: item.entries }) }})</span>
                            </li>
                        </ul>
                    </div>
                    <p v-if="result.summary.empty.length" class="text-gray-600 dark:text-gray-400">
                        {{ __('No text to translate in: :titles', { titles: result.summary.empty.map((e) => e.title).join(', ') }) }}
                    </p>
                    <div class="flex flex-wrap gap-2 pt-1">
                        <Button :href="urls.jobs" :text="__('See all exports')" />
                        <Button :href="urls.import" icon="upload" :text="__('Import a translation')" />
                    </div>
                </div>
            </Panel>
        </div>
    </div>
</template>
