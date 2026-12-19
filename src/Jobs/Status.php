<?php

namespace KareliaLabs\TranslationExport\Jobs;

use KareliaLabs\TranslationExport\Values;
use Statamic\Facades\Entry;

/**
 * The status of an export job:
 *
 *  - imported: every exported entry that still exists was imported into every target site
 *  - outdated: not all imported yet, and the source of an entry changed or was deleted since the export
 *  - partly:   some entries were imported into some sites
 *  - sent:     nothing imported yet
 */
final class Status
{
    public const SENT = 'sent';

    public const PARTLY = 'partly';

    public const IMPORTED = 'imported';

    public const OUTDATED = 'outdated';

    /** @return array{status: string, sites: array<string, array{imported: int, total: int}>, outdated: int, deleted: int} */
    public static function of(Job $job): array
    {
        $existing = [];
        $outdated = 0;
        $deleted = 0;

        foreach ($job->entries() as $id => $record) {
            $entry = Entry::find($id);

            if (! $entry) {
                $deleted++;

                continue;
            }

            $existing[] = (string) $id;

            foreach ($record['fields'] as $handle => $field) {
                if (Values::hash($entry->value($handle)) !== $field['hash']) {
                    $outdated++;
                    break;
                }
            }
        }

        $sites = [];
        $done = 0;
        $total = 0;

        foreach ($job->targets() as $site) {
            $imported = count(array_intersect(array_map('strval', array_keys($job->imported($site))), $existing));
            $sites[$site] = ['imported' => $imported, 'total' => count($existing)];
            $done += $imported;
            $total += count($existing);
        }

        $status = match (true) {
            $total > 0 && $done >= $total => self::IMPORTED,
            $outdated > 0 || $deleted > 0 => self::OUTDATED,
            $done > 0 => self::PARTLY,
            default => self::SENT,
        };

        return ['status' => $status, 'sites' => $sites, 'outdated' => $outdated, 'deleted' => $deleted];
    }
}
