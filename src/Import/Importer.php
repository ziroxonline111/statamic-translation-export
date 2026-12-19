<?php

namespace KareliaLabs\TranslationExport\Import;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use KareliaLabs\TranslationExport\Access;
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
 *
 * An entry is saved as the Control Panel would save it for the importing person:
 * with revisions on, a published entry they may not publish gets a working copy.
 */
final class Importer
{
    /** How an entry is saved: the entry itself, a working copy of it, or a new localization. */
    public const ENTRY = "entry";

    public const WORKING_COPY = "working-copy";

    public const DRAFT = "draft";

    public const PUBLISHED = "published";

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
            'title' => null,
            'collection' => $record['collection'],
            'exists' => (bool) $source,
            'visible' => false,
            'target' => null,
            'saveAs' => null,
            'allowed' => false,
            'denied' => false,
            'problem' => null,
            'notice' => null,
            'editUrl' => null,
            'fields' => [],
        ];

        if (! $source) {
            if (! Access::entry($user, $id, $record)) {
                return $this->hidden($plan);
            }

            $plan['visible'] = true;
            $plan['title'] = $record['title'];
            $plan['problem'] = __('This entry was deleted after the export, so its translation cannot be imported.');

            foreach ($record['fields'] as $handle => $field) {
                $plan['fields'][] = $this->unavailable($job, $site, $id, $handle, $field, $incoming);
            }

            return $plan;
        }

        $target = $source->in($site);
        $made = $target ?? $this->localize($source, $site);

        if (! $user->can('view', $made)) {
            return $this->hidden($plan);
        }

        // The source entry's title, as the preview always showed. Someone who may view only the target sees the
        // target's title, or the title in the file for a new localization, which would show the source's title now.
        $viewsSource = $user->can('view', $source);
        $plan['visible'] = true;
        $plan['title'] = (string) (($viewsSource ? $source->value('title') : $target?->value('title')) ?: $record['title']);
        $plan['target'] = $target ? ($target->published() ? 'published' : 'draft') : 'new';
        $plan['editUrl'] = $target ? $target->editUrl() : ($viewsSource ? $source->editUrl() : null);

        if (! $source->collection()->sites()->contains($site)) {
            $plan['problem'] = __('The collection is not available in :site.', ['site' => $siteName]);
        } elseif (! $user->can('edit', $made)) {
            $plan['problem'] = __('You do not have permission to edit this entry in :site.', ['site' => $siteName]);
            $plan['denied'] = true;
        } else {
            [$plan['saveAs'], $plan['problem'], $plan['notice']] = $this->saving($user, $target, $made, $siteName);
            $plan['allowed'] = $plan['problem'] === null;
        }

        foreach ($record['fields'] as $handle => $field) {
            $plan['fields'][] = $plan['allowed']
                ? $this->field($job, $site, $source, $target, $id, $handle, $field, $incoming)
                : $this->unavailable($job, $site, $id, $handle, $field, $incoming);
        }

        return $plan;
    }

    /** An entry the person may not view: nothing about it is shown, and it is not imported. */
    private function hidden(array $plan): array
    {
        return array_merge($plan, [
            'title' => null,
            'collection' => null,
            'exists' => null,
            'denied' => true,
            'problem' => __('You may not view this entry.'),
        ]);
    }

    /**
     * How the import saves an entry, as the Control Panel would for this person:
     *
     *  - a new localization is a draft, or published when the config says so and the person may publish it;
     *  - with revisions on, a published entry the person may not publish gets a working copy, and its published
     *    text stays as it is. If it already has a working copy, the entry is not imported: the import would
     *    replace that copy;
     *  - otherwise the entry itself is saved, and a working copy it has is left as it is.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} how it is saved, why it cannot be, and a notice
     */
    private function saving(User $user, ?EntryContract $target, EntryContract $made, string $siteName): array
    {
        if (! $target) {
            $publish = config('statamic-translation-export.publish_new_localizations', false) && $user->can('publish', $made);

            return [$publish ? self::PUBLISHED : self::DRAFT, null, null];
        }

        $revisions = $target->revisionsEnabled();

        if ($revisions && $target->published() && ! $user->can('publish', $target)) {
            if ($target->hasWorkingCopy()) {
                return [null, __('This entry has unpublished changes in :site (a working copy), and you may not publish it. The import would replace that working copy, so this entry is not imported. Ask someone who may publish the entry to publish or delete the working copy first.', ['site' => $siteName]), null];
            }

            return [self::WORKING_COPY, null, __('You may not publish this entry, so the import is saved as a working copy of the :site version. The published text stays as it is until someone who may publish the entry publishes the working copy.', ['site' => $siteName])];
        }

        $notice = $revisions && $target->hasWorkingCopy()
            ? __('This entry has unpublished changes in :site (a working copy). The import saves the entry itself and leaves the working copy as it is, so publishing the working copy later would replace the imported text.', ['site' => $siteName])
            : null;

        return [self::ENTRY, null, $notice];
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
        $exported = null;
        $flagged = false;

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

                // Text fields are stored as they are: HTML or a script link the source does not have is flagged.
                if ($state === 'changed' && $unit->kind === 'string') {
                    $exported ??= $this->extractor->units($definition, $record['value']);

                    if (AddedMarkup::adds(isset($exported[$unitId]) ? Inline::text($exported[$unitId]->tokens) : '', Inline::text($tokens))) {
                        $problems[] = __('The translation adds HTML or a link the source text does not have.');
                        $flagged = true;
                    }
                }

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

        if ($flagged && $out['changed']) {
            $out['warnings'][] = __('Not ticked: a translation adds HTML or a link that the source text does not have. Check it before you tick this field.');
        }

        $out['flagged'] = $flagged;
        $out['selectable'] = $out['changed'];
        $out['selected'] = $out['changed'] && ! $out['outdated'] && ! $flagged;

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
            'flagged' => false,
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
     * @return array{entries: int, fields: int, created: int, published: int, workingCopies: int, done: string[], at: string}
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
        $hidden = collect($plan['entries'])->filter(fn ($entry) => ! $entry['visible'] && $entry['denied'])->pluck('id')->all();

        foreach (array_unique($keys) as $key) {
            [$entry, $field] = $fields[$key] ?? [null, null];

            if (! $entry && in_array(explode('|', (string) $key)[0], $hidden, true)) {
                throw new AuthorizationException(__('You may not view this entry.'));
            }

            if (! $entry) {
                throw new ImportException(__('A chosen field is not part of this file.'));
            }

            if (! $entry['exists']) {
                throw new ImportException(__(':title was deleted after the export.', ['title' => $entry['title']]));
            }

            if (! $entry['allowed']) {
                if ($entry['denied']) {
                    throw new AuthorizationException($entry['problem'] ?? __('You do not have permission to edit this entry.'));
                }

                throw new ImportException($entry['problem'] ?? __('This entry cannot be imported.'));
            }

            if ($field['changed']) {
                $chosen[$entry['id']][] = $field;
            }
        }

        // How each entry is saved, decided for all of them before anything is written.
        $writes = [];
        $siteName = Site::get($site)->name();

        foreach ($chosen as $id => $changes) {
            $source = Entry::find($id);
            $target = $source->in($site);
            $entry = $target ?? $this->localize($source, $site);
            [$saveAs, $problem] = $this->saving($user, $target, $entry, $siteName);

            if ($problem !== null) {
                throw new ImportException($problem);
            }

            $writes[] = [$id, $entry, ! $target, $saveAs, $changes];
        }

        $now = Carbon::now();
        $result = ['entries' => 0, 'fields' => 0, 'created' => 0, 'published' => 0, 'workingCopies' => 0];
        $done = [];

        foreach ($writes as [$id, $entry, $new, $saveAs, $changes]) {
            if ($new) {
                $entry->published($saveAs === self::PUBLISHED);
            }

            // As the Control Panel saves an edit by someone who may not publish: as a working copy, made from a
            // copy of the entry, so that the published entry stays as it is, also in memory.
            $edit = $saveAs === self::WORKING_COPY ? clone $entry : $entry;

            foreach ($changes as $field) {
                $edit->set($field['handle'], $field['value']);
            }

            if ($saveAs === self::WORKING_COPY) {
                $edit->makeWorkingCopy()->user($user)->save();
                $result['workingCopies']++;
            } else {
                $edit->updateLastModified($user)->save();
            }

            $result['entries']++;
            $result['fields'] += count($changes);
            $result['created'] += $new ? 1 : 0;
            $result['published'] += $new && $saveAs === self::PUBLISHED ? 1 : 0;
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
     * draft: apply publishes it when the config says so and the person may publish.
     */
    public function localize(EntryContract $source, string $site): EntryContract
    {
        $origin = $source->collection()->originBehavior() === 'root' ? $source->root() : $source;

        return $origin->makeLocalization($site)->published(false);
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

        foreach (Inline::clean($tokens, $codes) as [$type, $value]) {
            if ($type === 'o') {
                $stack[] = [$value, (string) ($codes[$value][1]['type'] ?? '')];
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
