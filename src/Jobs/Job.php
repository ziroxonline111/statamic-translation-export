<?php

namespace KareliaLabs\TranslationExport\Jobs;

use Illuminate\Support\Arr;
use KareliaLabs\TranslationExport\Segments\Unit;

/**
 * One export: who made it and when, the source site, the target sites, the
 * format, and per entry the exported fields. For each field the record keeps the
 * stored value as it was exported (so an import puts the text into the layout
 * it was translated from) and, per segment, a hash of the source text and the
 * data behind its inline codes.
 */
final class Job
{
    public function __construct(private array $data) {}

    public function id(): string
    {
        return $this->data['id'];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->data, $key, $default);
    }

    public function set(string $key, mixed $value): self
    {
        Arr::set($this->data, $key, $value);

        return $this;
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function source(): string
    {
        return $this->data['source'];
    }

    /** @return string[] */
    public function targets(): array
    {
        return $this->data['targets'];
    }

    public function format(): string
    {
        return $this->data['format'];
    }

    /** @return array<string, array> by entry id */
    public function entries(): array
    {
        return $this->data['entries'] ?? [];
    }

    /** @return array<string, Unit> the units of a field, with the inline codes for one target site */
    public function units(string $entry, string $field, ?string $site = null): array
    {
        $units = [];
        $extra = $site ? ($this->data['extra_codes'][$site] ?? []) : [];

        foreach ($this->data['entries'][$entry]['fields'][$field]['units'] ?? [] as $id => $data) {
            $unit = Unit::fromArray($id, $data);
            $more = Unit::codesFromArray($extra["{$entry}/{$id}"] ?? []);

            $units[$id] = $more ? new Unit($unit->id, $unit->field, $unit->steps, $unit->kind, $unit->type, $unit->label, $unit->tokens, $unit->codes + $more) : $unit;
        }

        return $units;
    }

    /** Entries of the job that were imported into a site. */
    public function imported(string $site): array
    {
        return $this->data['imported'][$site] ?? [];
    }

    public function markImported(string $site, array $entries, string $at): void
    {
        foreach ($entries as $entry) {
            $this->data['imported'][$site][$entry] = $at;
        }
    }

    public function logImport(array $import): void
    {
        $this->data['imports'][] = $import;
    }

    /** @return array<string, string> exported file names by target site, and "zip" for the zip of all */
    public function files(): array
    {
        return $this->data['files'] ?? [];
    }

    public function unitCount(): int
    {
        $count = 0;
        foreach ($this->entries() as $entry) {
            foreach ($entry['fields'] as $field) {
                $count += count($field['units']);
            }
        }

        return $count;
    }
}
