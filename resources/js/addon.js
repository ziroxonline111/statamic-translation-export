import Jobs from './pages/Jobs.vue';
import Export from './pages/Export.vue';
import Import from './pages/Import.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('statamic-translation-export::Jobs', Jobs);
    Statamic.$inertia.register('statamic-translation-export::Export', Export);
    Statamic.$inertia.register('statamic-translation-export::Import', Import);
});
