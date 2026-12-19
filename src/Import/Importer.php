<?php

namespace KareliaLabs\TranslationExport\Import;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use KareliaLabs\TranslationExport\Formats\Csv;
use KareliaLabs\TranslationExport\Formats\Xliff;
use KareliaLabs\TranslationExport\ImportException;
use KareliaLabs\TranslationExport\Jobs\Job;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Segments\Extractor;
use KareliaLabs\TranslationExport\Segments\Inline;
use KareliaLabs\TranslationExport\Segments\Rebuilder;
use KareliaLabs\TranslationExport\Segments\Unit;
use KareliaLabs\TranslationExport\Signature;
use KareliaLabs\TranslationExport\Values;
use Statamic\Contracts\Auth\User;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * Reads a returned file, works out what it would change (the preview), and
 * writes the chosen fields into the target site's localizations.
 *
 * A field is written only when at least one of its segments differs from the
 * text the target site shows now. Nothing else is touched: other fields, other
 * sites and the source entry stay as they are, byte for byte.
 */
final class Importer
{
    public function __construct(private Extractor $extractor = new Extractor) {}

    public static function maxUnits(): int
    {
        return (int) config('statamic-translation-export.max_segments', 20000);
    }

    /**
     * Reads the file and finds the export it belongs to.
     *
     * @return array{0: Job, 1: string, 2: array}
     */
    public function open(string $contents, string $filename): array
    {
        $parsed = $this->parse($contents, $filename);
        $stamp = Signature::parse($parsed['stamp']);

        if (! $stamp) {
            throw new ImportException(__('This file is not one of this site\'s translation exports, or its export details were removed. Import the file as it was exported.'));
        }

        [$id, $site, $signature] = $stamp;

        if (! Signature::verify($id, $site, $signature)) {
            throw new ImportException(__('This file was exported from another site, or its export details were changed. It cannot be imported here.'));
        }

        $job = Jobs::find($id);

        if (! $job) {
            throw new ImportException(__('The export this file belongs to no longer exists on this site. It may have been deleted from the list of exports.'));
        }

        if (! in_array($site, $job->targets(), true) || ! Site::get($site)) {
            throw new ImportException(__('This file is for a site that is not part of its export.'));
        }

        return [$job, $site, $parsed];
    }

    public function parse(string $contents, string $filename): array
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($extension === 'zip' || str_starts_with($contents, "PK\x03\x04")) {
            throw new ImportException(__('This is a zip file. Unzip it and import each language file on its own.'));
        }

        $start = ltrim(preg_replace('/^(\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', '', substr($contents, 0, 200)), "\0\r\n\t ");
        $xml = in_array($extension, ['xlf', 'xliff', 'xml'], true) || ($extension !== 'csv' && str_starts_with($start, '<'));

        return $xml ? Xliff::read($contents, self::maxUnits()) : Csv::read($contents, self::maxUnits());
    }

    /**
     * What the import would do. Nothing is saved.
     *
     * @return array{entries: array, unknown: string[], duplicates: string[]}
     */
    public function plan(User $user, Job $job, string $site, array $parsed): array
    {
        $known = [];
        $entries = [];

        foreach ($job->entries() as $id => $record) {
            foreach ($record['fields'] as $field) {
                foreach (array_keys($field['units']) as $unit) {
                    $known["{$id}/{$unit}"] = true;
                }
            }

            $entries[] = $this->entry($user, $job, $site, (string) $id, $record, $parsed['units']);
        }

        return [
            'entries' => $entries,
            'unknown' => array_values(array_diff(array_keys($parsed['units']), array_keys($known))),
            'duplicates' => array_values(array_unique($parsed['duplicates'])),
        ];
    }

    private function entry(User $user, Job $job, string $site, string $id, array $record, array $incoming): array
    {
        $source = Entry::find($id);
        $siteName = Site::get($site)->name();

        $plan = [
            'id' => $id,
            'title' => $record['title'],
            'collection' => $record['collection'],
            'exists' => (bool) $source,
            'target' => null,
            'allowed' => false,
            'problem' => null,
            'notice' => null,
            'editUrl' => null,
            'fields' => [],
        ];

        if (! $source) {
            $plan['problem'] = __('This entry was deleted after the export, so its translation cannot be imported.');

            foreach ($record['fields'] as $handle => $field) {
                $plan['fields'][] = $this->unavailable($job, $site, $id, $handle, $field, $incoming);
            }

            return $plan;
        }

        $target = $source->in($site);
        $made = $target ?? $this->localize($source, $site);

        $plan['title'] = (string) ($source->value('title') ?: $record['title']);
        $plan['target'] = $target ? ($target->published() ? 'published' : 'draft') : 'new';
        $plan['editUrl'] = ($target ?? $source)->editUrl();

        if (! $source->collection()->sites()->contains($site)) {
            $plan['problem'] = __('The collection is not available in :site.', ['site' => $siteName]);
        } elseif (! $user->can('edit', $made)) {
            $plan['problem'] = __('You do not have permission to edit this entry in :site.', ['site' => $siteName]);
        } else {
            $plan['allowed'] = true;
        }

        // The import saves the entry itself. A working copy is left as it is, and publishing it later would win.
        if ($target && $target->revisionsEnabled() && $target->hasWorkingCopy()) {
            $plan['notice'] = __('This entry has unpublished changes in :site (a working copy). The import saves the entry itself and leaves the working copy as it is, so publishing the working copy later would replace the imported text.', ['site' => $siteName]);
        }

        foreach ($record['fields'] as $handle => $field) {
            $plan['fields'][] = $plan['allowed']
                ? $this->field($job, $site, $source, $target, $id, $handle, $field, $incoming)
                : $this->unavailable($job, $site, $id, $handle, $field, $incoming);
        }

        return $plan;
    }

    private function field(Job $job, string $site, EntryContract $source, ?EntryContract $target, string $id, string $handle, array $record, array $incoming): array
    {
        $units = $job->units($id, $handle, $site);
        $definition = $source->blueprint()->field($handle);
        $siteName = Site::get($site)->name();

        $out = $this->blank($id, $handle, $record);

        if (! $definition || ! $definition->isLocalizable() || $definition->type() !== $record['type']) {
            $out['warnings'][] = __('This field is no longer a localizable :type field in the blueprint, so it is not imported.', ['type' => $record['type']]);
            $out['segments'] = $this->incomingOnly($units, $id, $incoming);

            return $out;
        }

        // The source as it is now.
        $sourceValue = $source->value($handle);
        $sourceUnits = $this->extractor->units($definition, $sourceValue);
        $out['outdated'] = Values::hash($sourceValue) !== $record['hash'];

        // The target as it is now: its own value, or the one it takes from its origin.
        $own = $target && $target->has($handle);
        $reuse = array_map(fn (Unit $unit) => $unit->codes, $units);
        $current = $target ? $this->extractor->units($definition, $target->value($handle), $reuse) : [];
        $out['current'] = $own ? 'own' : ($target ? 'inherited' : 'none');

        $base = $record['value'];

        if ($own && Values::sameLayout($units, $current)) {
            $base = $target->get($handle);
            $out['base'] = 'target';
        } elseif ($own) {
            $out['warnings'][] = __('The :site version of this field is laid out differently from the exported text: paragraphs, sets or rows were added, removed or moved since. Importing gives it the layout of the export.', ['site' => $siteName]);
        }

        $replacements = [];
        $counts = array_fill_keys(['changed', 'unchanged', 'empty', 'missing', 'source'], 0);

        foreach ($units as $unitId => $unit) {
            $full = "{$id}/{$unitId}";
            $present = array_key_exists($full, $incoming);
            $tokens = $present ? $incoming[$full] : [];
            $problems = [];

            $sourceState = ! isset($sourceUnits[$unitId])
                ? 'gone'
                : ($sourceUnits[$unitId]->hash() !== $record['units'][$unitId]['hash'] ? 'changed' : 'same');

            if ($sourceState !== 'same') {
                $counts['source']++;
            }

            if (! $present) {
                $state = 'missing';
            } elseif (! Inline::hasText($tokens)) {
                $state = 'empty';
            } else {
                $standalone = count(array_filter($record['units'][$unitId]['codes'] ?? [], fn ($code) => ($code[0] ?? null) === 'n'));
                $content = $this->content($unit, $tokens, $problems, $standalone);
                $state = isset($current[$unitId]) && Unit::canonicalOf($unit->kind, $tokens, $unit->codes) === $current[$unitId]->canonical()
                    ? 'unchanged'
                    : 'changed';

                // Into the target's own copy only what changed; into the exported layout every translated segment.
                if ($state === 'changed' || $out['base'] === 'export') {
                    $replacements[] = [$unit, $content];
                }
            }

            $counts[$state]++;

            $out['segments'][] = [
                'id' => $unitId,
                'label' => $unit->label,
                'state' => $state,
                'source' => $sourceState,
                'current' => isset($current[$unitId]) ? self::runs($current[$unitId]->kind, $current[$unitId]->tokens, $current[$unitId]->codes) : null,
                'incoming' => $present ? self::runs($unit->kind, $tokens, $unit->codes) : null,
                'problems' => $problems,
            ];
        }

        $out['counts'] = $counts;
        $out['changed'] = $counts['changed'] > 0;

        if ($out['changed']) {
            $out['value'] = Rebuilder::apply($base, $replacements);
        }

        if ($counts['source']) {
            $out['warnings'][] = trans_choice(
                ':count segment changed in the source after the export. The translation is of the earlier text.|:count segments changed in the source after the export. The translations are of the earlier text.',
                $counts['source'],
            );
        } elseif ($out['outdated']) {
            $out['warnings'][] = __('Other content of this field changed in the source after the export. Importing writes the field as it was exported.');
        }

        if ($out['changed'] && ($blank = $counts['empty'] + $counts['missing'])) {
            $out['warnings'][] = $out['base'] === 'target'
                ? trans_choice(':count segment has no translation in the file and keeps its current text.|:count segments have no translation in the file and keep their current text.', $blank)
                : trans_choice(':count segment has no translation in the file and keeps the source text.|:count segments have no translation in the file and keep the source text.', $blank);
        }

        $out['selectable'] = $out['changed'];
        $out['selected'] = $out['changed'] && ! $out['outdated'];

        return $out;
    }

    /** A field that cannot be imported: only the incoming text is shown. */
    private function unavailable(Job $job, string $site, string $id, string $handle, array $record, array $incoming): array
    {
        $out = $this->blank($id, $handle, $record);
        $out['segments'] = $this->incomingOnly($job->units($id, $handle, $site), $id, $incoming);

        return $out;
    }

    private function blank(string $id, string $handle, array $record): array
    {
        return [
            'key' => "{$id}|{$handle}",
            'handle' => $handle,
            'label' => $record['label'],
            'type' => $record['type'],
            'current' => 'none',
            'base' => 'export',
            'outdated' => false,
            'changed' => false,
            'selectable' => false,
            'selected' => false,
            'warnings' => [],
            'counts' => [],
            'segments' => [],
        ];
    }

    private function incomingOnly(array $units, string $id, array $incoming): array
    {
        $segments = [];

        foreach ($units as $unitId => $unit) {
            $tokens = $incoming["{$id}/{$unitId}"] ?? null;
            $segments[] = [
                'id' => $unitId,
                'label' => $unit->label,
                'state' => $tokens === null ? 'missing' : (Inline::hasText($tokens) ? 'changed' : 'empty'),
                'source' => 'same',
                'current' => null,
                'incoming' => $tokens === null ? null : self::runs($unit->kind, $tokens, $unit->codes),
                'problems' => [],
            ];
        }

        return $segments;
    }

    /** The new content of one segment: a string, or inline Bard nodes. */
    private function content(Unit $unit, array $tokens, array &$problems, int $standalone = 0): string|array
    {
        if ($unit->kind === 'string') {
            if (count($tokens) > 1 || ($tokens[0][0] ?? 't') !== 't') {
                $problems[] = __('Tags in a plain text field were left out.');
            }

            return Inline::text($tokens);
        }

        $found = [];
        $nodes = Inline::nodes($tokens, $unit->codes, $found);

        if ($found) {
            $problems[] = __('Tags that are not in the export were left out, and their text kept.');
        }

        if (count(Inline::standalone($tokens)) < $standalone) {
            $problems[] = __('A line break or image in the source is missing from the translation.');
        }

        return $nodes;
    }

    /**
     * Writes the chosen fields. Every field is checked before anything is saved,
     * and a field the person may not edit stops the whole import.
     *
     * @param  string[]  $keys  "entry|field" keys from the preview
     * @return array{entries: int, fields: int, created: int, file: string}
     */
    public function apply(User $user, Job $job, string $site, array $parsed, array $keys): array
    {
        $plan = $this->plan($user, $job, $site, $parsed);
        $fields = [];

        foreach ($plan['entries'] as $entry) {
            foreach ($entry['fields'] as $field) {
                $fields[$field['key']] = [$entry, $field];
            }
        }

        $chosen = [];

        foreach (array_unique($keys) as $key) {
            [$entry, $field] = $fields[$key] ?? [null, null];

            if (! $entry) {
                throw new ImportException(__('A chosen field is not part of this file.'));
            }

            if (! $entry['exists']) {
                throw new ImportException(__(':title was deleted after the export.', ['title' => $entry['title']]));
            }

            if (! $entry['allowed']) {
                throw new AuthorizationException($entry['problem'] ?? __('You do not have permission to edit this entry.'));
            }

            if ($field['changed']) {
                $chosen[$entry['id']][] = $field;
            }
        }

        $now = Carbon::now();
        $result = ['entries' => 0, 'fields' => 0, 'created' => 0];
        $done = [];

        foreach ($chosen as $id => $changes) {
            $source = Entry::find($id);
            $target = $source->in($site);
            $new = ! $target;
            $target ??= $this->localize($source, $site);

            foreach ($changes as $field) {
                $target->set($field['handle'], $field['value']);
            }

            $target->updateLastModified($user)->save();

            $result['entries']++;
            $result['fields'] += count($changes);
            $result['created'] += $new ? 1 : 0;
            $done[] = $id;
        }

        // An entry whose every segment already reads as in the file needs no import.
        foreach ($plan['entries'] as $entry) {
            if ($entry['allowed'] && ! isset($chosen[$entry['id']]) && $entry['fields'] && collect($entry['fields'])->every(
                fn ($field) => ! $field['changed'] && $field['segments'] && collect($field['segments'])->every(fn ($s) => $s['state'] === 'unchanged')
            )) {
                $done[] = $entry['id'];
            }
        }

        $result['done'] = $done;
        $result['at'] = $now->toIso8601String();

        return $result;
    }

    /**
     * A new localization, as Statamic makes one in the Control Panel: from the
     * collection's origin choice (the root entry, or the exported entry). It is a
     * draft unless the config says otherwise.
     */
    public function localize(EntryContract $source, string $site): EntryContract
    {
        $origin = $source->collection()->originBehavior() === 'root' ? $source->root() : $source;

        return $origin->makeLocalization($site)
            ->published((bool) config('statamic-translation-export.publish_new_localizations', false));
    }

    /**
     * Text with its formatting, for the preview: [{t, m: [mark types]}] and {br: true}
     * for a line break. Plain text, so the browser never renders markup from a file.
     */
    public static function runs(string $kind, array $tokens, array $codes): array
    {
        if ($kind === 'string') {
            return [['t' => Inline::text($tokens), 'm' => []]];
        }

        $runs = [];
        $stack = [];

        foreach ($tokens as [$type, $value]) {
            if ($type === 'o') {
                $stack[] = [$value, ($codes[$value][0] ?? null) === 'm' ? (string) ($codes[$value][1]['type'] ?? '') : null];
            } elseif ($type === 'c') {
                for ($i = count($stack) - 1; $i >= 0; $i--) {
                    if ($stack[$i][0] === $value) {
                        array_splice($stack, $i, 1);
                        break;
                    }
                }
            } elseif ($type === 't') {
                $runs[] = ['t' => $value, 'm' => array_values(array_unique(array_filter(array_column($stack, 1))))];
            } else {
                $node = ($codes[$value][0] ?? null) === 'n' ? $codes[$value][1] : null;
                $runs[] = ($node['type'] ?? null) === 'hardBreak'
                    ? ['br' => true]
                    : ['t' => '['.($node['type'] ?? '?').']', 'm' => ['code-placeholder']];
            }
        }

        return $runs;
    }
}
