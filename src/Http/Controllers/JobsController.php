<?php

namespace KareliaLabs\TranslationExport\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Inertia;
use KareliaLabs\TranslationExport\Access;
use KareliaLabs\TranslationExport\Import\Pending;
use KareliaLabs\TranslationExport\Jobs\Job;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Jobs\Status;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Statamic;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Tools > Translation Export: the exports the person may see, their status and their files. */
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

        if (! Access::delete(User::current(), $found)) {
            throw new AuthorizationException(__('Only the person who made this export, or a super user, can delete it.'));
        }

        Jobs::delete($found->id());

        return ['jobs' => $this->rows()];
    }

    private function find(string $id): Job
    {
        return Jobs::find($id) ?? throw new NotFoundHttpException(__('This export no longer exists.'));
    }

    /** The exports the person may see: those whose sites and entries they all have access to. */
    private function rows(): array
    {
        $user = User::current();
        $people = [];
        $person = function ($id) use ($user, &$people) {
            $key = (string) $id;
            $people[$key] ??= ($id === null ? null : User::find($id)) ?? false;

            return self::person($people[$key] ?: null, $user->isSuper());
        };

        return Jobs::all()->filter(fn (Job $job) => Access::job($user, $job))->map(function (Job $job) use ($user, $person) {
            $status = Status::of($job);
            $site = fn ($handle) => Site::get($handle)?->name() ?? $handle;
            $file = fn ($name) => cp_route('karelia-translation-export.file', [$job->id(), $name]);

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
                'user' => $person($job->get('user')),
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
                'imports' => collect($job->get('imports', []))->map(fn ($import) => [
                    'at' => $import['at'],
                    'site' => $site($import['site']),
                    'user' => $person($import['user'] ?? null),
                    'entries' => $import['entries'],
                    'fields' => $import['fields'],
                    'name' => $import['file'],
                    'url' => $file($import['file']),
                ])->reverse()->values()->all(),
                // As Access::delete: the list already holds only exports the person may see.
                'canDelete' => $user->isSuper() || (string) $job->get('user') === (string) $user->id(),
            ];
        })->values()->all();
    }

    /** A person's name. Super users also see the email address. */
    private static function person(?UserContract $found, bool $super): string
    {
        if (! $found) {
            return __('Deleted user');
        }

        $name = trim((string) ($found->get('name') ?: $found->get('first_name').' '.$found->get('last_name')));

        if ($super) {
            return $name !== '' ? "{$name} ({$found->email()})" : (string) $found->email();
        }

        return $name !== '' ? $name : __('A user without a name');
    }
}
