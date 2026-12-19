<?php

namespace KareliaLabs\TranslationExport;

use Illuminate\Support\Collection;
use KareliaLabs\TranslationExport\Jobs\Job;
use Statamic\Contracts\Auth\User;
use Statamic\Facades\Collection as Collections;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * Who may do what. The addon's own permission opens Tools > Translation Export.
 * On top of it, Statamic's permissions decide per entry and site: exporting
 * needs permission to view the entries, importing needs permission to edit them
 * in the target site, and an export (its row in the list and its files) needs
 * view access to everything in it. Only the person who made an export, or a
 * super user, may delete it.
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
     * seeing the job, opening its files or deleting it needs access to all of it.
     */
    public static function job(User $user, Job $job): bool
    {
        if ($user->isSuper()) {
            return true;
        }

        foreach (array_merge([$job->source()], $job->targets()) as $site) {
            if (! self::site($user, $site)) {
                return false;
            }
        }

        foreach ($job->entries() as $id => $record) {
            if (! self::entry($user, (string) $id, $record)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the person may see an exported entry: permission to view it or,
     * when it was deleted after the export, to view the entries of the collection
     * it was in. When that collection is gone too, only super users may.
     */
    public static function entry(User $user, string $id, array $record): bool
    {
        if ($user->isSuper()) {
            return true;
        }

        if ($entry = Entry::find($id)) {
            return $user->can('view', $entry);
        }

        $collection = Collections::find((string) ($record['collection'] ?? ''));

        return $collection !== null && $user->can('view', $collection);
    }

    /** Deleting an export: the person who made it, while they may still see all of it, or a super user. */
    public static function delete(User $user, Job $job): bool
    {
        return $user->isSuper()
            || ((string) $job->get('user') === (string) $user->id() && self::job($user, $job));
    }
}
