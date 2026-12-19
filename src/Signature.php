<?php

namespace KareliaLabs\TranslationExport;

/**
 * Every exported file carries a stamp: the job id, the target site and an HMAC
 * of both made with the site's APP_KEY. A file without a valid stamp, or with the
 * stamp of another site, is refused before anything in it is read.
 */
final class Signature
{
    private const PREFIX = 'kte1';

    public static function stamp(string $job, string $site): string
    {
        return self::PREFIX.':'.$job.':'.$site.':'.self::sign($job, $site);
    }

    /** @return array{0: string, 1: string, 2: string}|null job id, site and signature */
    public static function parse(?string $stamp): ?array
    {
        if (! preg_match('/^'.self::PREFIX.':([0-9A-Z]{26}):([A-Za-z0-9_-]{1,64}):([0-9a-f]{40})$/', trim((string) $stamp), $m)) {
            return null;
        }

        return [$m[1], $m[2], $m[3]];
    }

    public static function verify(string $job, string $site, string $signature): bool
    {
        return hash_equals(self::sign($job, $site), $signature);
    }

    private static function sign(string $job, string $site): string
    {
        return substr(hash_hmac('sha256', "karelia-translation-export|{$job}|{$site}", self::key()), 0, 40);
    }

    private static function key(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }

        if ($key === '') {
            throw new \RuntimeException('The application key (APP_KEY) is not set, so exports cannot be signed.');
        }

        return $key;
    }
}
