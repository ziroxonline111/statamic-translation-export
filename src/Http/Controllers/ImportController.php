<?php

namespace KareliaLabs\TranslationExport\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use KareliaLabs\TranslationExport\Access;
use KareliaLabs\TranslationExport\Import\Importer;
use KareliaLabs\TranslationExport\Import\Pending;
use KareliaLabs\TranslationExport\ImportException;
use KareliaLabs\TranslationExport\Jobs\Job;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;

/**
 * Import: upload a translated file, see what it would change, and apply the
 * fields you choose. The preview saves nothing.
 */
class ImportController extends CpController
{
    public function create()
    {
        $this->authorize(Access::PERMISSION);

        return Inertia::render('statamic-translation-export::Import', [
            'maxUploadKb' => self::maxKb(),
            'multisite' => Site::hasMultiple(),
            'urls' => [
                'preview' => cp_route('karelia-translation-export.preview'),
                'jobs' => cp_route('karelia-translation-export.index'),
                'export' => cp_route('karelia-translation-export.export'),
            ],
        ]);
    }

    public function preview(Request $request, Importer $importer)
    {
        $this->authorize(Access::PERMISSION);
        $user = User::current();

        $request->validate(
            ['file' => ['required', 'file', 'max:'.self::maxKb()]],
            ['file.max' => __('The file is larger than :max KB.', ['max' => self::maxKb()])],
        );

        $upload = $request->file('file');
        $contents = (string) file_get_contents($upload->getRealPath());
        $name = $upload->getClientOriginalName();

        [$job, $site, $parsed] = $this->open($importer, $contents, $name);

        // The upload is kept for Apply only once its preview could be made.
        $plan = $importer->plan($user, $job, $site, $parsed);
        $token = Pending::store($job->id(), $site, $user, $contents, $name);

        try {
            return $this->present($job, $site, $plan, $token, $name);
        } catch (\Throwable $e) {
            Pending::forget($job->id(), $token);

            throw $e;
        }
    }

    public function apply(Request $request, Importer $importer, string $job, string $token)
    {
        $this->authorize(Access::PERMISSION);
        $user = User::current();

        $request->validate(['fields' => 'present|array', 'fields.*' => 'string']);

        $pending = Pending::find($job, $token, $user);

        if (! $pending) {
            throw ValidationException::withMessages(['file' => __('This preview has expired. Upload the file again.')]);
        }

        [$found, $site, $parsed] = $this->open($importer, $pending['contents'], $pending['name']);

        if ($found->id() !== $job) {
            throw ValidationException::withMessages(['file' => __('This file belongs to another export.')]);
        }

        try {
            $result = $importer->apply($user, $found, $site, $parsed, $request->input('fields', []));
        } catch (ImportException $e) {
            throw ValidationException::withMessages(['fields' => $e->getMessage()]);
        }

        $stored = Pending::complete($job, $token, $site, $pending['name']);

        Jobs::update($job, function (Job $record) use ($site, $result, $stored, $user) {
            $record->markImported($site, $result['done'], $result['at']);
            $record->logImport([
                'at' => $result['at'],
                'user' => $user->id(),
                'site' => $site,
                'entries' => $result['entries'],
                'created' => $result['created'],
                'published' => $result['published'],
                'workingCopies' => $result['workingCopies'],
                'fields' => $result['fields'],
                'file' => $stored,
            ]);
        });

        return [
            'entries' => $result['entries'],
            'fields' => $result['fields'],
            'created' => $result['created'],
            'published' => $result['published'],
            'workingCopies' => $result['workingCopies'],
            'site' => Site::get($site)->name(),
            'jobs' => cp_route('karelia-translation-export.index'),
        ];
    }

    /** Reads the file, and checks that the person may work in the site it is for. */
    private function open(Importer $importer, string $contents, string $name): array
    {
        try {
            [$job, $site, $parsed] = $importer->open($contents, $name);
        } catch (ImportException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        if (! Access::site(User::current(), $site)) {
            throw new AuthorizationException(__('This file is for :site, and you do not have access to that site.', ['site' => Site::get($site)->name()]));
        }

        return [$job, $site, $parsed];
    }

    private function present(Job $job, string $site, array $plan, string $token, string $name): array
    {
        $entries = collect($plan['entries'])->map(function ($entry) {
            $entry['fields'] = collect($entry['fields'])->map(fn ($field) => Arr::except($field, ['value']))->all();

            return $entry;
        });

        $fields = $entries->flatMap(fn ($entry) => $entry['fields']);

        return [
            'token' => $token,
            'file' => $name,
            'applyUrl' => cp_route('karelia-translation-export.apply', [$job->id(), $token]),
            'job' => [
                'id' => $job->id(),
                'createdAt' => $job->get('created_at'),
                'source' => Site::get($job->source())?->name() ?? $job->source(),
                'format' => $job->format() === 'csv' ? 'CSV' : 'XLIFF 1.2',
            ],
            'site' => ['handle' => $site, 'name' => Site::get($site)->name()],
            'entries' => $entries->all(),
            'unknown' => count($plan['unknown']),
            'duplicates' => count($plan['duplicates']),
            'totals' => [
                'entries' => $entries->count(),
                'changed' => $fields->where('changed', true)->count(),
                'blocked' => $entries->filter(fn ($entry) => $entry['problem'])->count(),
                'outdated' => $fields->where('outdated', true)->count(),
                'flagged' => $fields->where('flagged', true)->count(),
                'workingCopies' => $entries->where('saveAs', 'working-copy')->count(),
            ],
        ];
    }

    public static function maxKb(): int
    {
        return (int) config('statamic-translation-export.max_upload_kb', 10240);
    }
}
