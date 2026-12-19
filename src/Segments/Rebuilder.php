<?php

namespace KareliaLabs\TranslationExport\Segments;

/**
 * Puts translated segments into a field's stored value. Everything else in the
 * value (sets, rows, attributes, images, toggles) stays as it is.
 */
final class Rebuilder
{
    /**
     * @param  array<int, array{0: Unit, 1: string|array}>  $replacements  a unit and its new content:
     *                                                                     a string, or inline Bard nodes
     */
    public static function apply(mixed $base, array $replacements): mixed
    {
        foreach ($replacements as [$unit, $content]) {
            [$found, $current] = Path::get($base, $unit->steps);

            if (! $found) {
                throw new \RuntimeException("The segment {$unit->id} has no place in the field.");
            }

            if ($unit->kind === 'string') {
                // Surrounding white space (a markdown field's last line break) stays as it was.
                $old = is_string($current) || is_int($current) || is_float($current) ? (string) $current : '';
                $lead = $trail = '';

                if (trim($old) !== '') {
                    preg_match('/^\s*/u', $old, $m);
                    $lead = $m[0] ?? '';
                    preg_match('/\s*$/u', $old, $m);
                    $trail = $m[0] ?? '';
                }

                $new = $lead.trim((string) $content).$trail;

                $base = Path::set($base, $unit->steps, $new);

                continue;
            }

            if ($unit->kind === 'block') {
                $node = is_array($current) ? $current : [];

                if ($content === []) {
                    unset($node['content']);
                } else {
                    $node['content'] = $content;
                }

                $base = Path::set($base, $unit->steps, $node);

                continue;
            }

            $base = Path::set($base, $unit->steps, $content);
        }

        return $base;
    }
}
