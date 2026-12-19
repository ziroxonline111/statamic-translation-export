<script setup>
import { ref } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Alert, Badge, Button, Description, Header, Heading, Panel } from '@statamic/cms/ui';
import { http } from '../http.js';
import { formatTime, statusBadge } from '../format.js';

const props = defineProps({
    jobs: { type: Array, default: () => [] },
    multisite: { type: Boolean, default: true },
    pro: { type: Boolean, default: true },
    urls: { type: Object, required: true },
});

const jobs = ref(props.jobs);
const confirming = ref(null);
const busy = ref(null);
const error = ref(null);

async function remove(job) {
    busy.value = job.id;
    error.value = null;
    try {
        const response = await http().delete(`${props.urls.base}/jobs/${job.id}`);
        jobs.value = response.data.jobs;
        confirming.value = null;
        Statamic.$toast.success(__('Export deleted'));
    } catch (e) {
        error.value = e.response?.data?.message ?? __('Something went wrong. Please try again.');
    } finally {
        busy.value = null;
    }
}

function progress(target) {
    return __(':done of :total', { done: target.imported, total: target.total });
}
</script>

<template>
    <Head :title="__('Translation Export')" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="__('Translation Export')" icon="dictionary-language-book">
            <Button :href="urls.import" icon="upload" :text="__('Import translation')" />
            <Button :href="urls.export" variant="primary" icon="download" :text="__('New export')" />
        </Header>

        <Description
            class="-mt-4 mb-6"
            :text="__('Send entries to your translators as XLIFF or CSV, then import the translated file. You see every change before anything is saved.')"
        />

        <Alert
            v-if="!multisite"
            variant="warning"
            class="mb-6"
            :heading="__('This site has only one language')"
            :text="__('Translation Export works between the sites of a Statamic multisite install, which needs Statamic Pro. Add a second site under Configuration > Sites to get started.')"
        />

        <Alert v-if="error" variant="error" class="mb-6" :text="error" />

        <Panel v-if="!jobs.length">
            <div class="flex flex-col items-center gap-2 px-6 py-12 text-center">
                <Heading :text="__('No exports yet')" size="lg" />
                <p class="max-w-md text-sm text-gray-600 dark:text-gray-400">
                    {{ __('Choose entries and the languages to translate them into. You get one file per language to send to your translators, and every export is listed here.') }}
                </p>
                <Button class="mt-2" :href="urls.export" variant="primary" :text="__('New export')" />
            </div>
        </Panel>

        <Panel v-else :heading="jobs.length === 1 ? __('1 export') : __(':count exports', { count: jobs.length })">
            <div class="hidden gap-4 border-b border-gray-200 px-4 py-2 text-xs font-medium text-gray-500 lg:grid lg:grid-cols-[9.5rem_8rem_minmax(0,1fr)_minmax(0,1.2fr)_6rem_8.5rem_minmax(0,1fr)] dark:border-gray-800 dark:text-gray-400">
                <span>{{ __('Date') }}</span>
                <span>{{ __('Person') }}</span>
                <span>{{ __('Entries') }}</span>
                <span>{{ __('Languages') }}</span>
                <span>{{ __('Format') }}</span>
                <span>{{ __('Status') }}</span>
                <span>{{ __('Files') }}</span>
            </div>

            <ul class="divide-y divide-gray-200 dark:divide-gray-800">
                <li
                    v-for="job in jobs"
                    :key="job.id"
                    :data-job="job.id"
                    :data-status="job.status"
                    class="grid gap-x-4 gap-y-2 px-4 py-4 text-sm lg:grid-cols-[9.5rem_8rem_minmax(0,1fr)_minmax(0,1.2fr)_6rem_8.5rem_minmax(0,1fr)]"
                >
                    <div class="flex gap-2 lg:block">
                        <span class="w-24 shrink-0 text-gray-500 lg:hidden">{{ __('Date') }}</span>
                        <span class="font-medium tabular-nums">{{ formatTime(job.createdAt) }}</span>
                    </div>

                    <div class="flex gap-2 lg:block">
                        <span class="w-24 shrink-0 text-gray-500 lg:hidden">{{ __('Person') }}</span>
                        <span class="min-w-0 break-words">{{ job.user }}</span>
                    </div>

                    <div class="flex gap-2 lg:block">
                        <span class="w-24 shrink-0 text-gray-500 lg:hidden">{{ __('Entries') }}</span>
                        <div class="min-w-0">
                            <div>{{ job.entries === 1 ? __('1 entry') : __(':count entries', { count: job.entries }) }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">
                                {{ job.collections.join(', ') }} · {{ __(':count words', { count: job.words.toLocaleString() }) }}
                            </div>
                        </div>
                    </div>

                    <div class="flex gap-2 lg:block">
                        <span class="w-24 shrink-0 text-gray-500 lg:hidden">{{ __('Languages') }}</span>
                        <div class="min-w-0">
                            <div class="text-gray-600 dark:text-gray-400">{{ __('From :site', { site: job.source }) }}</div>
                            <ul class="mt-0.5 space-y-0.5">
                                <li v-for="target in job.targets" :key="target.handle" class="flex flex-wrap items-baseline gap-x-1.5">
                                    <span class="font-medium">{{ target.name }}</span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('imported') }} {{ progress(target) }}</span>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div class="flex gap-2 lg:block">
                        <span class="w-24 shrink-0 text-gray-500 lg:hidden">{{ __('Format') }}</span>
                        <span>{{ job.format }}</span>
                    </div>

                    <div class="flex gap-2 lg:block">
                        <span class="w-24 shrink-0 text-gray-500 lg:hidden">{{ __('Status') }}</span>
                        <div>
                            <Badge size="sm" :color="statusBadge(job.status).color" :text="statusBadge(job.status).text" />
                            <p v-if="job.status === 'outdated'" class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                <template v-if="job.outdated">{{ job.outdated === 1 ? __('1 entry changed since the export') : __(':count entries changed since the export', { count: job.outdated }) }}</template>
                                <template v-if="job.outdated && job.deleted">, </template>
                                <template v-if="job.deleted">{{ job.deleted === 1 ? __('1 entry deleted') : __(':count entries deleted', { count: job.deleted }) }}</template>
                            </p>
                        </div>
                    </div>

                    <div class="flex gap-2 lg:block">
                        <span class="w-24 shrink-0 text-gray-500 lg:hidden">{{ __('Files') }}</span>
                        <div class="min-w-0 space-y-1">
                            <template v-if="job.canManage">
                                <ul class="space-y-0.5">
                                    <li v-for="file in job.files" :key="file.name">
                                        <a :href="file.url" class="text-blue-600 hover:underline dark:text-blue-400" :title="file.name">{{ file.label }}</a>
                                    </li>
                                </ul>
                                <details v-if="job.imports.length" class="text-xs">
                                    <summary class="cursor-pointer text-gray-600 dark:text-gray-400">
                                        {{ job.imports.length === 1 ? __('1 import') : __(':count imports', { count: job.imports.length }) }}
                                    </summary>
                                    <ul class="mt-1 space-y-1">
                                        <li v-for="item in job.imports" :key="item.name">
                                            <a :href="item.url" class="text-blue-600 hover:underline dark:text-blue-400">{{ item.site }}</a>,
                                            {{ formatTime(item.at) }}, {{ item.user }}:
                                            {{ item.fields === 1 ? __('1 field') : __(':count fields', { count: item.fields }) }}
                                        </li>
                                    </ul>
                                </details>
                                <div class="pt-1">
                                    <div v-if="confirming === job.id" class="space-y-2">
                                        <p class="text-xs">{{ __('Delete this export and its files? Files sent for translation can no longer be imported.') }}</p>
                                        <div class="flex gap-2">
                                            <Button size="xs" variant="danger" :text="__('Delete')" :loading="busy === job.id" @click="remove(job)" />
                                            <Button size="xs" :text="__('Keep')" @click="confirming = null" />
                                        </div>
                                    </div>
                                    <Button v-else size="xs" variant="subtle" icon="trash" :text="__('Delete')" @click="confirming = job.id" />
                                </div>
                            </template>
                            <span v-else class="text-xs text-gray-500 dark:text-gray-400">{{ __('You do not have access to every entry and site in this export.') }}</span>
                        </div>
                    </div>
                </li>
            </ul>
        </Panel>
    </div>
</template>
