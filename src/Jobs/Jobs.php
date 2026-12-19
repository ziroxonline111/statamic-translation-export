<?php

namespace KareliaLabs\TranslationExport\Jobs;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Export jobs are kept on the site's own disk, one folder per job:
 *
 *   storage/statamic/translation-export/{job}/job.json   the record
 *   storage/statamic/translation-export/{job}/files/     the exported files
 *   storage/statamic/translation-export/{job}/imports/   files that were imported
 *   storage/statamic/translation-export/{job}/pending/   uploads waiting for Apply
 */
final class Jobs
{
    public const ID = '/^[0-9A-Z]{26}$/';

    public static function root(): string
    {
        return rtrim((string) config('statamic-translation-export.path', storage_path('statamic/translation-export')), '/\\');
    }

    public static function valid(?string $id): bool
    {
        return is_string($id) && preg_match(self::ID, $id) === 1;
    }

    public static function path(string $id, string $sub = ''): string
    {
        if (! self::valid($id)) {
            throw new \InvalidArgumentException('Not a job id.');
        }

        return self::root().DIRECTORY_SEPARATOR.$id.($sub !== '' ? DIRECTORY_SEPARATOR.$sub : '');
    }

    public static function find(?string $id): ?Job
    {
        if (! self::valid($id) || ! File::exists($file = self::path($id, 'job.json'))) {
            return null;
        }

        $data = json_decode(File::get($file), true);

        return is_array($data) ? new Job($data) : null;
    }

    /** @return Collection<int, Job> newest first */
    public static function all(): Collection
    {
        if (! File::isDirectory(self::root())) {
            return collect();
        }

        return collect(File::directories(self::root()))
            ->map(fn ($dir) => self::find(basename($dir)))
            ->filter()
            ->sortByDesc(fn (Job $job) => $job->get('created_at').$job->id())
            ->values();
    }

    public static function save(Job $job): void
    {
        File::ensureDirectoryExists(self::path($job->id()));

        $file = self::path($job->id(), 'job.json');
        $temp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';

        File::put($temp, json_encode($job->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        File::move($temp, $file);
    }

    /** Changes a job under a lock, so two imports at once do not lose each other's records. */
    public static function update(string $id, callable $change): ?Job
    {
        if (! File::exists(self::path($id, 'job.json'))) {
            return null;
        }

        $lock = fopen(self::path($id, '.lock'), 'c');
        flock($lock, LOCK_EX);

        try {
            $job = self::find($id);

            if (! $job) {
                return null;
            }

            $change($job);
            self::save($job);

            return $job;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function delete(string $id): void
    {
        File::deleteDirectory(self::path($id));
    }
}
