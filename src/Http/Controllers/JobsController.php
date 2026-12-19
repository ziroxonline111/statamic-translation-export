<?php

namespace KareliaLabs\TranslationExport\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Inertia;
use KareliaLabs\TranslationExport\Access;
use KareliaLabs\TranslationExport\Import\Pending;
use KareliaLabs\TranslationExport\Jobs\Job;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Jobs\Status;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Statamic;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Tools > Translation Export: every export, its status and its files. */
class JobsController extends CpController
{
    public function index()
    {
        $this->authorize(Access::PERMISSION);
        Pending::clean();

        return Inertia::render('statamic-translation-export::Jobs', [
            'jobs' => $this->rows(),
            'multisite' => Site::hasMultiple(),
            'pro' => Statamic::pro(),
            'urls' => [
                'jobs' => cp_route('karelia-translation-export.jobs'),
                'export' => cp_route('karelia-translation-export.export'),
                'import' => cp_route('karelia-translation-export.import'),
                'base' => cp_route('karelia-translation-export.index'),
            ],
        ]);
    }

    public function list()
    {
        $this->authorize(Access::PERMISSION);

        return ['jobs' => $this->rows()];
    }

    public function file(string $job, string $name)
    {
        $this->authorize(Access::PERMISSION);
        $found = $this->find($job);

        if (! Access::job(User::current(), $found)) {
            throw new AuthorizationException(__('You do not have access to every entry and site in this export.'));
        }

        $path = null;
        if (in_array($name, $found->files(), true)) {
            $path = Jobs::path($found->id(), 'files/'.$name);
        } elseif (in_array($name, array_column($found->get('imports', []), 'file'), true)) {
            $path = Jobs::path($found->id(), 'imports/'.$name);
        }

        if (! $path || ! is_file($path)) {
            throw new NotFoundHttpException(__('This file no longer exists.'));
        }

        return response()->download($path, $name, [
            'Content-Type' => match (pathinfo($name, PATHINFO_EXTENSION)) {
                'zip' => 'application/zip',
                'csv' => 'text/csv; charset=UTF-8',
                default => 'application/x-xliff+xml; charset=UTF-8',
            },
        ]);
    }

    public function destroy(string $job)
    {
        $this->authorize(Access::PERMISSION);
        $found = $this->find($job);

        if (! Access::job(User::current(), $found)) {
            throw new AuthorizationException(__('You do not have access to every entry and site in this export, so you cannot delete it.'));
        }

        Jobs::delete($found->id());

        return ['jobs' => $this->rows()];
    }

    private function find(string $id): Job
    {
        return Jobs::find($id) ?? throw new NotFoundHttpException(__('This export no longer exists.'));
    }

    private function rows(): array
    {
        $user = User::current();
        $people = [];

        return Jobs::all()->map(function (Job $job) use ($user, &$people) {
            $status = Status::of($job);
            $allowed = Access::job($user, $job);
            $person = $job->get('user');
            $people[$person] ??= User::find($person);
            $site = fn ($handle) => Site::get($handle)?->name() ?? $handle;
            $file = fn ($name) => $allowed ? cp_route('karelia-translation-export.file', [$job->id(), $name]) : null;

            $files = [];
            foreach ($job->files() as $key => $name) {
                $files[] = [
                    'label' => $key === 'zip' ? __('All languages (zip)') : $site($key),
                    'name' => $name,
                    'url' => $file($name),
                ];
            }

            $collections = collect($job->entries())->pluck('collection')->unique()
                ->map(fn ($handle) => Collection::find($handle)?->title() ?? $handle)->values()->all();

            return [
                'id' => $job->id(),
                'createdAt' => $job->get('created_at'),
                'user' => $people[$person]?->name() ?: ($people[$person]?->email() ?? __('Deleted user')),
                'entries' => count($job->entries()),
                'collections' => $collections,
                'segments' => $job->unitCount(),
                'words' => (int) $job->get('words', 0),
                'source' => $site($job->source()),
                'targets' => collect($job->targets())->map(fn ($handle) => [
                    'handle' => $handle,
                    'name' => $site($handle),
                    'imported' => $status['sites'][$handle]['imported'] ?? 0,
                    'total' => $status['sites'][$handle]['total'] ?? 0,
                ])->all(),
                'format' => $job->format() === 'csv' ? 'CSV' : 'XLIFF 1.2',
                'status' => $status['status'],
                'outdated' => $status['outdated'],
                'deleted' => $status['deleted'],
                'files' => $files,
                'imports' => collect($job->get('imports', []))->map(function ($import) use ($site, $file, &$people) {
                    $people[$import['user']] ??= User::find($import['user']);

                    return [
                        'at' => $import['at'],
                        'site' => $site($import['site']),
                        'user' => $people[$import['user']]?->name() ?: ($people[$import['user']]?->email() ?? __('Deleted user')),
                        'entries' => $import['entries'],
                        'fields' => $import['fields'],
                        'name' => $import['file'],
                        'url' => $file($import['file']),
                    ];
                })->reverse()->values()->all(),
                'canManage' => $allowed,
            ];
        })->all();
    }
}
