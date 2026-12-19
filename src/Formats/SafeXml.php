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

    /**
     * Files from translation tools are sometimes UTF-16, with or without a byte
     * order mark. Everything is turned into UTF-8 before the file is checked, so
     * that the check reads what the parser reads, and a file that declares any
     * other encoding is refused.
     */
    private static function utf8(string $xml): string
    {
        $converted = false;

        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        } elseif (str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF")) {
            $xml = mb_convert_encoding(substr($xml, 2), 'UTF-8', str_starts_with($xml, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
            $converted = true;
        } elseif (str_starts_with($xml, "<\0") || str_starts_with($xml, "\0<")) {
            $xml = mb_convert_encoding($xml, 'UTF-8', str_starts_with($xml, "<\0") ? 'UTF-16LE' : 'UTF-16BE');
            $converted = true;
        }

        if (str_contains($xml, "\0") || ! mb_check_encoding($xml, 'UTF-8')) {
            throw new ImportException(__('The file is not UTF-8 or UTF-16 text.'));
        }

        if (preg_match('/^<\?xml\s[^>]*?\bencoding\s*=\s*(["\'])(.*?)\1/i', $xml, $m, PREG_OFFSET_CAPTURE)) {
            $declared = strtoupper(trim($m[2][0]));

            if ($converted && in_array($declared, ['UTF-16', 'UTF-16LE', 'UTF-16BE'], true)) {
                $xml = substr_replace($xml, 'UTF-8', $m[2][1], strlen($m[2][0]));
            } elseif (! in_array($declared, ['UTF-8', 'UTF8'], true)) {
                throw new ImportException(__('The file says its text is in :encoding. Only UTF-8 and UTF-16 files can be imported: save it as UTF-8 and import it again.', ['encoding' => mb_substr($m[2][0], 0, 40)]));
            }
        }

        return $xml;
    }
}
