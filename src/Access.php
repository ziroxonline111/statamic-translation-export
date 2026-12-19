<?php

namespace KareliaLabs\TranslationExport;

use Illuminate\Support\Collection;
use KareliaLabs\TranslationExport\Jobs\Job;
use Statamic\Contracts\Auth\User;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * Who may do what. The addon's own permission opens Tools > Translation Export.
 * On top of it, Statamic's permissions decide per entry and site: exporting
 * needs permission to view the entries, importing needs permission to edit them
 * in the target site, and a job's files need view access to everything in them.
 */
final class Access
{
    public const PERMISSION = 'use translation export';

    /** The sites the person may access. */
    public static function sites(User $user): Collection
    {
        return Site::all()->filter(fn ($site) => $user->isSuper() || $user->can('view', $site))->values();
    }

    public static function site(User $user, string $handle): bool
    {
        $site = Site::get($handle);

        return $site && ($user->isSuper() || $user->can('view', $site));
    }

    /**
     * A job's files hold the source text and the target sites' current text, so
     * opening them, or deleting the job, needs access to all of it.
     */
    public static function job(User $user, Job $job): bool
    {
        foreach (array_merge([$job->source()], $job->targets()) as $site) {
            if (! self::site($user, $site)) {
                return false;
            }
        }

        foreach (array_keys($job->entries()) as $id) {
            $entry = Entry::find($id);

            if ($entry && ! $user->can('view', $entry)) {
                return false;
            }
        }

        return true;
    }
}
