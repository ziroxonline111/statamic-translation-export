<?php

namespace KareliaLabs\TranslationExport\Segments;

/**
 * The address of a segment inside a field's stored value: a list of steps.
 * A step is an array key, a list index, or "#id" for a Replicator or Grid row
 * or a Bard set, so that rows are found by their id when they move.
 */
final class Path
{
    /**
     * The step to each item of a list: its row id when it has one that no other
     * item in the list shares, else its index.
     *
     * @return array<int|string, string>
     */
    public static function steps(array $list): array
    {
        $ids = array_map(fn ($item) => self::idOf($item), $list);
        $counts = array_count_values(array_filter($ids, fn ($id) => $id !== null));

        $steps = [];
        foreach ($list as $index => $item) {
            $id = $ids[$index];
            $steps[$index] = $id !== null && $counts[$id] === 1 ? '#'.$id : (string) $index;
        }

        return $steps;
    }

    public static function key(array $steps): string
    {
        return implode('/', $steps);
    }

    /** @return array{0: bool, 1: mixed} whether the path exists, and the value there */
    public static function get(mixed $value, array $steps): array
    {
        foreach ($steps as $step) {
            if (! is_array($value)) {
                return [false, null];
            }

            $key = self::find($value, (string) $step);

            if ($key === null) {
                return [false, null];
            }

            $value = $value[$key];
        }

        return [true, $value];
    }

    /** Returns the value with $new put at the path, which must exist. */
    public static function set(mixed $value, array $steps, mixed $new): mixed
    {
        if ($steps === []) {
            return $new;
        }

        $step = array_shift($steps);
        $key = is_array($value) ? self::find($value, (string) $step) : null;

        if ($key === null) {
            throw new \RuntimeException('A segment address does not exist in the field.');
        }

        $value[$key] = self::set($value[$key], $steps, $new);

        return $value;
    }

    private static function find(array $value, string $step): int|string|null
    {
        if (str_starts_with($step, '#')) {
            $id = substr($step, 1);

            foreach ($value as $key => $item) {
                if (self::idOf($item) === $id) {
                    return $key;
                }
            }

            return null;
        }

        if (array_key_exists($step, $value)) {
            return $step;
        }

        if (ctype_digit($step) && array_key_exists((int) $step, $value)) {
            return (int) $step;
        }

        return null;
    }

    private static function idOf(mixed $item): ?string
    {
        if (! is_array($item)) {
            return null;
        }

        $handle = config('statamic.system.row_id_handle', 'id');
        $id = $item[$handle] ?? $item['attrs']['id'] ?? null;

        return is_string($id) || is_int($id) ? (string) $id : null;
    }
}
