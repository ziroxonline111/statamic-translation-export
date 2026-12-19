<?php

namespace KareliaLabs\TranslationExport;

use KareliaLabs\TranslationExport\Segments\Unit;

final class Values
{
    /** A hash of a stored field value that does not depend on the order of its keys. */
    public static function hash(mixed $value): string
    {
        return hash('sha256', json_encode(self::sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => self::sortKeys($item), $value);
    }

    /**
     * Two copies of a field have the same layout when they have segments at the
     * same places, of the same kinds.
     *
     * @param  Unit[]  $a
     * @param  Unit[]  $b
     */
    public static function sameLayout(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }

        foreach ($a as $id => $unit) {
            if (! isset($b[$id]) || $b[$id]->kind !== $unit->kind) {
                return false;
            }
        }

        return true;
    }
}
