<?php

namespace KareliaLabs\TranslationExport\Segments;

use Statamic\Contracts\Entries\Entry;
use Statamic\Fields\Field;

/**
 * Finds the translatable segments of an entry. Only fields the blueprint marks
 * localizable are read. Text, textarea, markdown and Bard fields give segments,
 * also when they sit inside Replicator, Grid, Group or Bard sets. Every other
 * localizable field type is reported as skipped.
 *
 * Values are read as they are stored, without the fieldtypes' processing, so
 * that writing them back changes nothing but the text.
 */
final class Extractor
{
    public const TEXT_TYPES = ['text', 'textarea', 'markdown'];

    public const NESTED_TYPES = ['replicator', 'grid', 'group'];

    /**
     * @return array{fields: array<string, array{type: string, label: string, value: mixed, units: Unit[]}>, skipped: array<int, array{field: string, label: string, type: string}>}
     */
    public function entry(Entry $entry): array
    {
        $fields = [];
        $skipped = [];

        foreach ($this->localizableFields($entry) as $handle => $field) {
            $value = $entry->value($handle);

            if (! $this->supported($field->type())) {
                $skipped[] = ['field' => $handle, 'label' => $field->display(), 'type' => $field->type()];

                continue;
            }

            $units = $this->units($field, $value, [], $skipped);

            if ($units) {
                $fields[$handle] = [
                    'type' => $field->type(),
                    'label' => $field->display(),
                    'value' => $value,
                    'units' => $units,
                ];
            }
        }

        return ['fields' => $fields, 'skipped' => $skipped];
    }

    /** @return array<string, Field> */
    public function localizableFields(Entry $entry): array
    {
        return $entry->blueprint()->fields()->all()
            ->filter(fn (Field $field) => $field->isLocalizable() && $field->visibility() !== 'computed')
            ->all();
    }

    public function supported(string $type): bool
    {
        return in_array($type, self::TEXT_TYPES, true) || $type === 'bard' || in_array($type, self::NESTED_TYPES, true);
    }

    /**
     * The segments of one field's stored value.
     *
     * @param  array<string, array>  $reuse  Codes by unit id, reused for matching marks (see Codes).
     * @return array<string, Unit> by unit id
     */
    public function units(Field $field, mixed $value, array $reuse = [], ?array &$skipped = null): array
    {
        $units = [];
        $skipped ??= [];

        $this->walk($field, $value, [], [$field->display()], [$field->display()], $field->handle(), $units, $skipped, $reuse);

        return $units;
    }

    private function walk(Field $field, mixed $value, array $steps, array $labels, array $definition, string $root, array &$units, array &$skipped, array $reuse): void
    {
        $type = $field->type();

        if (in_array($type, self::TEXT_TYPES, true)) {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $text = trim((string) $value);

                if ($text !== '') {
                    $this->add($units, $root, $steps, 'string', $type, $labels, [['t', $text]], []);
                }
            }

            return;
        }

        if ($type === 'bard') {
            $this->bard($field, $value, $steps, $labels, $definition, $root, $units, $skipped, $reuse);

            return;
        }

        if ($type === 'replicator') {
            if (! is_array($value) || ! array_is_list($value)) {
                return;
            }

            $sets = $field->fieldtype()->flattenedSetsConfig();
            $stepMap = Path::steps($value);

            foreach ($value as $index => $row) {
                $set = is_array($row) ? ($row['type'] ?? null) : null;

                if (! is_string($set) || ! isset($sets[$set])) {
                    continue;
                }

                $display = __($sets[$set]['display'] ?? $set);

                foreach ($field->fieldtype()->fields($set)->all() as $handle => $nested) {
                    $this->walk(
                        $nested,
                        $row[$handle] ?? null,
                        [...$steps, $stepMap[$index], $handle],
                        [...$labels, ($index + 1).'. '.$display, $nested->display()],
                        [...$definition, $display, $nested->display()],
                        $root, $units, $skipped, $reuse,
                    );
                }
            }

            return;
        }

        if ($type === 'grid') {
            if (! is_array($value) || ! array_is_list($value)) {
                return;
            }

            $stepMap = Path::steps($value);

            foreach ($value as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                foreach ($field->fieldtype()->fields()->all() as $handle => $nested) {
                    $this->walk(
                        $nested,
                        $row[$handle] ?? null,
                        [...$steps, $stepMap[$index], $handle],
                        [...$labels, __('Row :number', ['number' => $index + 1]), $nested->display()],
                        [...$definition, $nested->display()],
                        $root, $units, $skipped, $reuse,
                    );
                }
            }

            return;
        }

        if ($type === 'group') {
            if (! is_array($value)) {
                return;
            }

            foreach ($field->fieldtype()->fields()->all() as $handle => $nested) {
                $this->walk(
                    $nested,
                    $value[$handle] ?? null,
                    [...$steps, $handle],
                    [...$labels, $nested->display()],
                    [...$definition, $nested->display()],
                    $root, $units, $skipped, $reuse,
                );
            }

            return;
        }

        // A field inside a Replicator, Grid, Group or Bard set that is not text.
        // It stays as it is in the source and is listed once in the summary.
        if ($steps !== [] && $value !== null && $value !== '' && $value !== []) {
            $label = implode(' > ', $definition);

            foreach ($skipped as $item) {
                if ($item['label'] === $label) {
                    return;
                }
            }

            $skipped[] = ['field' => $root, 'label' => $label, 'type' => $type];
        }
    }

    private function bard(Field $field, mixed $value, array $steps, array $labels, array $definition, string $root, array &$units, array &$skipped, array $reuse): void
    {
        if (is_string($value)) {
            if (trim($value) !== '') {
                $skipped[] = ['field' => $root, 'label' => implode(' > ', $definition), 'type' => 'bard (HTML)'];
            }

            return;
        }

        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            return;
        }

        if ($field->get('inline') && $this->isInlineContent($value)) {
            $id = $this->id($root, $steps);
            $codes = new Codes($reuse[$id] ?? []);
            $tokens = Inline::tokenize($value, $codes);

            if (Inline::hasText($tokens)) {
                $this->add($units, $root, $steps, 'inline', 'bard', $labels, $tokens, $codes->all());
            }

            return;
        }

        $this->bardNodes($field, $value, $steps, $labels, $definition, $root, $units, $skipped, $reuse);
    }

    private function bardNodes(Field $field, array $nodes, array $steps, array $labels, array $definition, string $root, array &$units, array &$skipped, array $reuse): void
    {
        $stepMap = Path::steps($nodes);

        foreach ($nodes as $index => $node) {
            if (! is_array($node) || ! is_string($node['type'] ?? null)) {
                continue;
            }

            $type = $node['type'];
            $nodeSteps = [...$steps, $stepMap[$index]];
            $nodeLabels = [...$labels, ($index + 1).'. '.$this->nodeName($type)];

            if ($type === 'set') {
                $values = $node['attrs']['values'] ?? null;
                $set = is_array($values) ? ($values['type'] ?? null) : null;
                $sets = $field->fieldtype()->flattenedSetsConfig();

                if (! is_string($set) || ! isset($sets[$set])) {
                    continue;
                }

                $display = __($sets[$set]['display'] ?? $set);

                foreach ($field->fieldtype()->fields($set)->all() as $handle => $nested) {
                    $this->walk(
                        $nested,
                        $values[$handle] ?? null,
                        [...$nodeSteps, 'attrs', 'values', $handle],
                        [...$labels, ($index + 1).'. '.$display, $nested->display()],
                        [...$definition, $display, $nested->display()],
                        $root, $units, $skipped, $reuse,
                    );
                }

                continue;
            }

            // Code is not translated: it stays as it is in the source.
            if ($type === 'codeBlock') {
                continue;
            }

            $content = $node['content'] ?? null;

            if (! is_array($content) || ! array_is_list($content)) {
                continue;
            }

            if ($this->isInlineContent($content)) {
                $id = $this->id($root, $nodeSteps);
                $codes = new Codes($reuse[$id] ?? []);
                $tokens = Inline::tokenize($content, $codes);

                if (Inline::hasText($tokens)) {
                    $this->add($units, $root, $nodeSteps, 'block', 'bard', $nodeLabels, $tokens, $codes->all());
                }

                continue;
            }

            $this->bardNodes($field, $content, [...$nodeSteps, 'content'], $nodeLabels, $definition, $root, $units, $skipped, $reuse);
        }
    }

    /** Inline content holds text or line breaks, where block content holds other blocks. */
    private function isInlineContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (is_array($node) && in_array($node['type'] ?? null, ['text', 'hardBreak'], true)) {
                return true;
            }
        }

        return false;
    }

    private function nodeName(string $type): string
    {
        return match ($type) {
            'paragraph' => __('Paragraph'),
            'heading' => __('Heading'),
            'bulletList' => __('Bullet list'),
            'orderedList' => __('Numbered list'),
            'listItem' => __('List item'),
            'blockquote' => __('Quote'),
            'table' => __('Table'),
            'tableRow' => __('Table row'),
            'tableCell', 'tableHeader' => __('Table cell'),
            default => ucfirst($type),
        };
    }

    private function id(string $root, array $steps): string
    {
        return $steps === [] ? $root : $root.'/'.Path::key($steps);
    }

    private function add(array &$units, string $root, array $steps, string $kind, string $type, array $labels, array $tokens, array $codes): void
    {
        $id = $this->id($root, $steps);
        $units[$id] = new Unit($id, $root, $steps, $kind, $type, implode(' > ', $labels), $tokens, $codes);
    }
}
