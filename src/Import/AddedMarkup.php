<?php

namespace KareliaLabs\TranslationExport\Import;

/**
 * Spots a translation of a text, textarea or markdown field that adds HTML, or
 * a javascript:, vbscript: or data: link, that its source text does not have.
 * Such text is stored as it is, and a template that prints the field unescaped
 * would run it, so the preview flags the segment and leaves the field unticked.
 */
final class AddedMarkup
{
    public static function adds(string $source, string $translation): bool
    {
        $before = self::inventory($source);

        foreach (self::inventory($translation) as $key => $count) {
            if ($count > ($before[$key] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> how often each kind of tag and link occurs in a text */
    private static function inventory(string $text): array
    {
        $found = [];

        // Tags by name and attribute names, so that an onerror or href added to a tag the source has counts too.
        preg_match_all('/<(\/?)([a-z][a-z0-9-]*)(?=[\s\/>]|$)([^>]*)/i', $text, $tags, PREG_SET_ORDER);

        foreach ($tags as [, $slash, $name, $rest]) {
            preg_match_all('/([^\s"\'>\/=]+)\s*=/', preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $rest), $attributes);
            $names = array_unique(array_map('strtolower', $attributes[1]));
            sort($names);
            $key = 'tag:'.$slash.strtolower($name).'['.implode(',', $names).']';
            $found[$key] = ($found[$key] ?? 0) + 1;
        }

        // Comments, CDATA sections and processing instructions.
        $found['tag:!?'] = preg_match_all('/<[!?]/', $text);

        // Links, also when written with entities or split by tabs and line breaks, as browsers read them.
        $plain = strtolower(preg_replace('/[\x00-\x1F\x7F]+/', '', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $found['url:javascript'] = preg_match_all('/javascript:/', $plain);
        $found['url:vbscript'] = preg_match_all('/vbscript:/', $plain);
        $found['url:data'] = preg_match_all('/(?<![a-z0-9+.\-])data:(?:[a-z0-9.+\-]+\/[a-z0-9.+\-]+)?(?:;[^,\s]*)?,/', $plain);

        return $found;
    }
}
