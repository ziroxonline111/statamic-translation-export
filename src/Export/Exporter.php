<?php

namespace KareliaLabs\TranslationExport\Export;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use KareliaLabs\TranslationExport\Formats\Csv;
use KareliaLabs\TranslationExport\Formats\Xliff;
use KareliaLabs\TranslationExport\Jobs\Job;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Segments\Extractor;
use KareliaLabs\TranslationExport\Segments\Unit;
use KareliaLabs\TranslationExport\Signature;
use KareliaLabs\TranslationExport\Values;
use Statamic\Contracts\Auth\User;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Site;
use ZipArchive;

/**
 * Makes an export job: reads the segments of each entry in the source site,
 * writes one file per target site (zipped when there are several) and keeps the
 * job record that the import checks the returned files against.
 */
final class Exporter
{
    public function __construct(private Extractor $extractor = new Extractor) {}

    /**
     * @param  Entry[]  $entries  the entries in the source site
     * @param  string[]  $targets  target site handles
     */
    public function export(User $user, string $source, array $targets, array $entries, string $format): Job
    {
        $id = strtoupper((string) Str::ulid());
        $now = Carbon::now();

        $record = [
            'id' => $id,
            'version' => 1,
            'created_at' => $now->toIso8601String(),
            'user' => $user->id(),
            'source' => $source,
            'targets' => array_values($targets),
            'format' => $format,
            'entries' => [],
            'empty' => [],
            'skipped' => [],
            'extra_codes' => [],
            'files' => [],
            'imports' => [],
            'imported' => [],
            'words' => 0,
        ];

        $files = array_fill_keys($targets, []);

        foreach ($entries as $entry) {
            $extracted = $this->extractor->entry($entry);
            $this->skipped($record['skipped'], $extracted['skipped'], $entry->id());

            $title = (string) ($entry->value('title') ?: $entry->slug() ?: $entry->id());

            if (! $extracted['fields']) {
                $record['empty'][] = ['id' => $entry->id(), 'title' => $title];

                continue;
            }

            $fields = [];
            foreach ($extracted['fields'] as $handle => $field) {
                $fields[$handle] = [
                    'type' => $field['type'],
                    'label' => $field['label'],
                    'hash' => Values::hash($field['value']),
                    'value' => $field['value'],
                    'units' => array_map(fn (Unit $unit) => $unit->toArray(), $field['units']),
                ];

                foreach ($field['units'] as $unit) {
                    $record['words'] += $unit->words();
                }
            }

            $record['entries'][$entry->id()] = [
                'title' => $title,
                'collection' => $entry->collectionHandle(),
                'fields' => $fields,
            ];

            foreach ($targets as $site) {
                $target = $entry->in($site);
                $units = [];

                foreach ($extracted['fields'] as $handle => $field) {
                    $prefill = $this->prefill($entry, $target, $handle, $field['units']);

                    foreach ($field['units'] as $unitId => $unit) {
                        $full = $entry->id().'/'.$unitId;
                        $existing = $prefill[$unitId] ?? null;
                        $codes = $existing ? $existing->codes : $unit->codes;

                        if ($existing && ($extra = array_diff_key($existing->codes, $unit->codes))) {
                            $record['extra_codes'][$site][$full] = $extra;
                        }

                        $units[] = [
                            'id' => $full,
                            'label' => $unit->label,
                            'source' => $unit->tokens,
                            'target' => $existing?->tokens,
                            'codes' => $codes,
                        ];
                    }
                }

                $files[$site][] = [
                    'id' => $entry->id(),
                    'title' => $title,
                    'context' => $title.' ('.$entry->collection()->title().')',
                    'units' => $units,
                ];
            }
        }

        $job = new Job($record);
        Jobs::save($job);

        $this->write($job, $files, $now);
        Jobs::save($job);

        return $job;
    }

    /**
     * The translation the target site already has for each segment, when its copy of
     * the field has the same layout as the source. Otherwise the targets stay empty.
     *
     * @param  Unit[]  $units
     * @return array<string, Unit>
     */
    private function prefill(Entry $source, ?Entry $target, string $handle, array $units): array
    {
        if (! $target || ! $target->has($handle)) {
            return [];
        }

        $field = $source->blueprint()->field($handle);
        $reuse = array_map(fn (Unit $unit) => $unit->codes, $units);
        $existing = $this->extractor->units($field, $target->get($handle), $reuse);

        return Values::sameLayout($units, $existing) ? $existing : [];
    }

    private function skipped(array &$all, array $found, string $entry): void
    {
        foreach ($found as $item) {
            $key = $item['label'].'|'.$item['type'];
            $all[$key] ??= ['label' => $item['label'], 'type' => $item['type'], 'entries' => 0];
            $all[$key]['entries']++;
        }
    }

    private function write(Job $job, array $files, Carbon $now): void
    {
        $dir = Jobs::path($job->id(), 'files');
        File::ensureDirectoryExists($dir);

        $source = Site::get($job->source());
        $short = strtolower(substr($job->id(), -6));
        $date = $now->format('Y-m-d');
        $extension = $job->format() === 'csv' ? 'csv' : 'xlf';
        $names = [];

        foreach ($files as $site => $entries) {
            $target = Site::get($site);
            $file = [
                'stamp' => Signature::stamp($job->id(), $site),
                'source' => self::language($source->locale()),
                'target' => self::language($target->locale()),
                'note' => __('Exported from :source for :target. Keep the inline tags, such as <g id="1">, around the words they belong to.', [
                    'source' => $source->name(),
                    'target' => $target->name(),
                ]),
                'entries' => $entries,
            ];

            $name = "{$date}-{$job->source()}-{$site}-{$short}.{$extension}";
            File::put($dir.DIRECTORY_SEPARATOR.$name, $extension === 'csv' ? Csv::write($file) : Xliff::write($file));
            $names[$site] = $name;
        }

        if (count($names) > 1) {
            $zip = new ZipArchive;
            $zipName = "{$date}-{$job->source()}-{$short}.zip";
            $zip->open($dir.DIRECTORY_SEPARATOR.$zipName, ZipArchive::CREATE | ZipArchive::OVERWRITE);

            foreach ($names as $name) {
                $zip->addFile($dir.DIRECTORY_SEPARATOR.$name, $name);
            }

            $zip->close();
            $names['zip'] = $zipName;
        }

        $job->set('files', $names);
    }

    public static function language(string $locale): string
    {
        return str_replace('_', '-', $locale);
    }
}
