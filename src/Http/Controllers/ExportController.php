<?php

namespace KareliaLabs\TranslationExport\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use KareliaLabs\TranslationExport\Access;
use KareliaLabs\TranslationExport\Export\Exporter;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Statamic;

/**
 * Export: choose the source site, the target sites, the format and the entries,
 * and download one file per target site.
 */
class ExportController extends CpController
{
    public const MAX_ENTRIES = 2000;

    public function create()
    {
        $this->authorize(Access::PERMISSION);
        $user = User::current();

        $collections = Collection::all()
            ->filter(fn ($collection) => $collection->sites()->count() > 1 && $user->can('view', $collection))
            ->map(fn ($collection) => [
                'handle' => $collection->handle(),
                'title' => $collection->title(),
                'sites' => $collection->sites()->values()->all(),
            ])
            ->sortBy('title')
            ->values();

        return Inertia::render('statamic-translation-export::Export', [
            'sites' => Access::sites($user)->map(fn ($site) => [
                'handle' => $site->handle(),
                'name' => $site->name(),
                'locale' => $site->locale(),
            ])->values(),
            'collections' => $collections,
            'multisite' => Site::hasMultiple(),
            'pro' => Statamic::pro(),
            'urls' => [
                'entries' => cp_route('karelia-translation-export.entries'),
                'store' => cp_route('karelia-translation-export.store'),
                'jobs' => cp_route('karelia-translation-export.index'),
                'import' => cp_route('karelia-translation-export.import'),
            ],
        ]);
    }

    /** The entries of a collection in a site, for ticking in the list. */
    public function entries(Request $request)
    {
        $this->authorize(Access::PERMISSION);
        $user = User::current();

        $request->validate(['collection' => 'required|string', 'site' => 'required|string']);
        $collection = Collection::find($request->collection);

        if (! $collection || ! $user->can('view', $collection)) {
            throw new AuthorizationException(__('You do not have permission to view this collection.'));
        }

        if (! Access::site($user, $request->site)) {
            throw new AuthorizationException(__('You do not have access to this site.'));
        }

        $sites = $collection->sites()->values()->all();

        $entries = Entry::query()
            ->where('collection', $collection->handle())
            ->where('site', $request->site)
            ->get()
            ->filter(fn ($entry) => $user->can('view', $entry))
            ->sortBy(fn ($entry) => mb_strtolower((string) $entry->value('title')))
            ->map(fn ($entry) => [
                'id' => $entry->id(),
                'title' => (string) ($entry->value('title') ?: $entry->slug()),
                'published' => $entry->published(),
                'updated' => $entry->lastModified()?->toIso8601String(),
                'sites' => collect($sites)->mapWithKeys(function ($site) use ($entry) {
                    $localization = $entry->in($site);

                    return [$site => $localization ? ($localization->published() ? 'published' : 'draft') : null];
                })->all(),
            ])
            ->values();

        return ['entries' => $entries, 'sites' => $sites];
    }

    public function store(Request $request)
    {
        $this->authorize(Access::PERMISSION);
        $user = User::current();

        $data = $request->validate([
            'source' => 'required|string',
            'targets' => 'required|array|min:1',
            'targets.*' => 'required|string|distinct',
            'format' => 'required|in:xliff,csv',
            'entries' => 'required|array|min:1|max:'.self::MAX_ENTRIES,
            'entries.*' => 'required|string|distinct',
        ], [
            'targets.required' => __('Choose at least one site to translate into.'),
            'entries.required' => __('Choose at least one entry.'),
        ]);

        if (! Access::site($user, $data['source'])) {
            throw new AuthorizationException(__('You do not have access to the source site.'));
        }

        foreach ($data['targets'] as $target) {
            if ($target === $data['source']) {
                throw ValidationException::withMessages(['targets' => __('A target site cannot be the source site.')]);
            }

            if (! Access::site($user, $target)) {
                throw new AuthorizationException(__('You do not have access to :site.', ['site' => $target]));
            }
        }

        $entries = [];
        foreach ($data['entries'] as $id) {
            $entry = Entry::find($id);

            if (! $entry || $entry->locale() !== $data['source']) {
                throw ValidationException::withMessages(['entries' => __('An entry you chose no longer exists in the source site.')]);
            }

            if (! $user->can('view', $entry)) {
                throw new AuthorizationException(__('You do not have permission to view :title.', ['title' => $entry->value('title')]));
            }

            foreach ($data['targets'] as $target) {
                if (! $entry->collection()->sites()->contains($target)) {
                    throw ValidationException::withMessages(['targets' => __('The :collection collection is not available in :site.', [
                        'collection' => $entry->collection()->title(),
                        'site' => Site::get($target)->name(),
                    ])]);
                }
            }

            $entries[] = $entry;
        }

        $job = (new Exporter)->export($user, $data['source'], $data['targets'], $entries, $data['format']);

        if (! $job->entries()) {
            Jobs::delete($job->id());

            throw ValidationException::withMessages(['entries' => __('None of the chosen entries has text to translate in its localizable fields.')]);
        }

        $files = $job->files();
        $download = $files['zip'] ?? reset($files);

        return [
            'job' => $job->id(),
            'download' => cp_route('karelia-translation-export.file', [$job->id(), $download]),
            'file' => $download,
            'summary' => [
                'entries' => count($job->entries()),
                'segments' => $job->unitCount(),
                'words' => (int) $job->get('words'),
                'empty' => $job->get('empty', []),
                'skipped' => array_values($job->get('skipped', [])),
            ],
        ];
    }
}
