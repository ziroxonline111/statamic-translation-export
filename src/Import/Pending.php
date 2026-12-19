<?php

namespace KareliaLabs\TranslationExport\Import;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use Statamic\Contracts\Auth\User;

/**
 * An uploaded file waits here between the preview and Apply. Apply reads the
 * file again from here, so nothing the browser sends back can change the text
 * that is written. Only the person who uploaded it can apply it, within a day.
 */
final class Pending
{
    public const LIFETIME = 86400;

    public static function store(string $job, string $site, User $user, string $contents, string $name): string
    {
        self::clean();

        $token = bin2hex(random_bytes(16));
        $dir = Jobs::path($job, 'pending');
        File::ensureDirectoryExists($dir);

        File::put($dir.DIRECTORY_SEPARATOR.$token.'.upload', $contents);
        File::put($dir.DIRECTORY_SEPARATOR.$token.'.json', json_encode([
            'user' => $user->id(),
            'site' => $site,
            'name' => self::safeName($name),
            'at' => time(),
        ]));

        return $token;
    }

    /** @return array{contents: string, name: string, site: string}|null */
    public static function find(string $job, string $token, User $user): ?array
    {
        if (! Jobs::valid($job) || ! preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }

        $dir = Jobs::path($job, 'pending');
        $meta = json_decode((string) @file_get_contents($dir.DIRECTORY_SEPARATOR.$token.'.json'), true);

        if (! is_array($meta) || ($meta['user'] ?? null) !== $user->id() || ($meta['at'] ?? 0) < time() - self::LIFETIME
            || ! File::exists($dir.DIRECTORY_SEPARATOR.$token.'.upload')) {
            return null;
        }

        return [
            'contents' => File::get($dir.DIRECTORY_SEPARATOR.$token.'.upload'),
            'name' => $meta['name'],
            'site' => $meta['site'],
        ];
    }

    /** Keeps the applied file with the job, and returns its name there. */
    public static function complete(string $job, string $token, string $site, string $name): string
    {
        $imports = Jobs::path($job, 'imports');
        File::ensureDirectoryExists($imports);

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'csv' ? 'csv' : 'xlf';
        // Part of the token makes the name unique, also for two imports in the same second.
        $stored = Carbon::now()->format('Y-m-d-His')."-{$site}-".substr($token, 0, 8).".{$extension}";

        if (File::exists($imports.DIRECTORY_SEPARATOR.$stored)) {
            $stored = Carbon::now()->format('Y-m-d-His')."-{$site}-{$token}.{$extension}";
        }

        $pending = Jobs::path($job, 'pending');

        File::move($pending.DIRECTORY_SEPARATOR.$token.'.upload', $imports.DIRECTORY_SEPARATOR.$stored);
        File::delete($pending.DIRECTORY_SEPARATOR.$token.'.json');

        return $stored;
    }

    /** Deletes an upload that will not be applied. */
    public static function forget(string $job, string $token): void
    {
        if (! Jobs::valid($job) || ! preg_match('/^[0-9a-f]{32}$/', $token)) {
            return;
        }

        $dir = Jobs::path($job, 'pending');
        File::delete([$dir.DIRECTORY_SEPARATOR.$token.'.upload', $dir.DIRECTORY_SEPARATOR.$token.'.json']);
    }

    /** Deletes uploads of every export that were previewed more than a day ago and never applied. */
    public static function clean(): void
    {
        foreach (File::glob(Jobs::root().DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'pending'.DIRECTORY_SEPARATOR.'*') as $file) {
            if (is_file($file) && filemtime($file) < time() - self::LIFETIME) {
                File::delete($file);
            }
        }
    }

    private static function safeName(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($name));

        return substr($name ?: 'upload', 0, 120);
    }
}
