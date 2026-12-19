<?php

namespace KareliaLabs\TranslationExport\Formats;

use DOMDocument;
use DOMElement;
use KareliaLabs\TranslationExport\ImportException;

/**
 * Parses uploaded XML without network access and without entities: a file with
 * a DOCTYPE or an entity declaration is refused before it is parsed, entities are
 * never substituted, and nothing outside the file is loaded.
 */
final class SafeXml
{
    private const FLAGS = LIBXML_NONET;

    public static function load(string $xml): DOMDocument
    {
        $xml = self::utf8($xml);

        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml)) {
            throw new ImportException(__('The file declares a document type or entities, which is not allowed. Export a new file and send that one.'));
        }

        [$dom, $error] = self::parse($xml);

        if (! $dom) {
            throw new ImportException(__('The file is not valid XML: :error', ['error' => $error]));
        }

        if ($dom->doctype !== null) {
            throw new ImportException(__('The file declares a document type or entities, which is not allowed. Export a new file and send that one.'));
        }

        return $dom;
    }

    /** Parses one segment's markup from a CSV cell. Null when it is not well formed. */
    public static function fragment(string $markup): ?DOMElement
    {
        if (preg_match('/<!/', $markup)) {
            return null;
        }

        [$dom] = self::parse('<t xmlns="'.Markup::NS.'">'.$markup.'</t>');

        return $dom?->documentElement;
    }

    /** @return array{0: ?DOMDocument, 1: string} */
    private static function parse(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument;
            $ok = $xml !== '' && $dom->loadXML($xml, self::FLAGS);

            if (! $ok) {
                $first = libxml_get_errors()[0] ?? null;

                return [null, $first ? trim($first->message).' (line '.$first->line.')' : 'unknown error'];
            }

            return [$dom, ''];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Files from translation tools are sometimes UTF-16. Everything is read as UTF-8. */
    private static function utf8(string $xml): string
    {
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        } elseif (str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF")) {
            $encoding = str_starts_with($xml, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            $xml = mb_convert_encoding(substr($xml, 2), 'UTF-8', $encoding);
            $xml = preg_replace('/^(<\?xml[^>]*encoding=["\'])UTF-16(["\'])/i', '${1}UTF-8${2}', $xml);
        }

        if (! mb_check_encoding($xml, 'UTF-8')) {
            throw new ImportException(__('The file is not UTF-8 or UTF-16 text.'));
        }

        return $xml;
    }
}
