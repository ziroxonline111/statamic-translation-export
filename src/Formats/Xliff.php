<?php

namespace KareliaLabs\TranslationExport\Formats;

use DOMDocument;
use DOMElement;
use DOMXPath;
use KareliaLabs\TranslationExport\ImportException;

/**
 * XLIFF 1.2: one <file> per target language, one <group> per entry and one
 * <trans-unit> per segment. Segments that already have a translation in the
 * target site carry it in <target state="needs-review-translation">.
 */
final class Xliff
{
    public const VERSION = '1.0.0';

    /**
     * @param  array{stamp: string, source: string, target: string, note: string, entries: array}  $file
     */
    public static function write(array $file): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $xliff = $dom->createElementNS(Markup::NS, 'xliff');
        $xliff->setAttribute('version', '1.2');
        $dom->appendChild($xliff);

        $node = $dom->createElementNS(Markup::NS, 'file');
        $node->setAttribute('original', $file['stamp']);
        $node->setAttribute('source-language', $file['source']);
        $node->setAttribute('target-language', $file['target']);
        $node->setAttribute('datatype', 'plaintext');
        $node->setAttribute('date', gmdate('Y-m-d\TH:i:s\Z'));
        self::indent($xliff, 1);
        $xliff->appendChild($node);

        $header = $dom->createElementNS(Markup::NS, 'header');
        $tool = $dom->createElementNS(Markup::NS, 'tool');
        $tool->setAttribute('tool-id', 'karelia-translation-export');
        $tool->setAttribute('tool-name', 'Karelia Translation Export');
        $tool->setAttribute('tool-version', self::VERSION);
        $tool->setAttribute('tool-company', 'Karelia Labs');
        $note = $dom->createElementNS(Markup::NS, 'note', '');
        $note->appendChild($dom->createTextNode($file['note']));
        self::indent($node, 2);
        $node->appendChild($header);
        self::indent($header, 3);
        $header->appendChild($tool);
        self::indent($header, 3);
        $header->appendChild($note);
        self::indent($header, 2);

        $body = $dom->createElementNS(Markup::NS, 'body');
        self::indent($node, 2);
        $node->appendChild($body);

        foreach ($file['entries'] as $entry) {
            $group = $dom->createElementNS(Markup::NS, 'group');
            $group->setAttribute('id', 'entry-'.$entry['id']);
            $group->setAttribute('resname', $entry['title']);
            self::indent($body, 3);
            $body->appendChild($group);

            $context = $dom->createElementNS(Markup::NS, 'note');
            $context->appendChild($dom->createTextNode($entry['context']));
            self::indent($group, 4);
            $group->appendChild($context);

            foreach ($entry['units'] as $unit) {
                $tu = $dom->createElementNS(Markup::NS, 'trans-unit');
                $tu->setAttribute('id', $unit['id']);
                $tu->setAttribute('resname', $unit['label']);
                $tu->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                self::indent($group, 4);
                $group->appendChild($tu);

                $source = $dom->createElementNS(Markup::NS, 'source');
                Markup::appendTo($source, $unit['source'], $unit['codes']);
                self::indent($tu, 5);
                $tu->appendChild($source);

                if ($unit['target'] !== null) {
                    $target = $dom->createElementNS(Markup::NS, 'target');
                    $target->setAttribute('state', 'needs-review-translation');
                    Markup::appendTo($target, $unit['target'], $unit['codes']);
                    self::indent($tu, 5);
                    $tu->appendChild($target);
                }

                self::indent($tu, 4);
            }

            self::indent($group, 3);
        }

        self::indent($body, 2);
        self::indent($node, 1);
        self::indent($xliff, 0);

        return $dom->saveXML();
    }

    /** White space between elements, never inside a segment. */
    private static function indent(DOMElement $parent, int $depth): void
    {
        $parent->appendChild($parent->ownerDocument->createTextNode("\n".str_repeat('  ', $depth)));
    }

    /**
     * @return array{stamp: ?string, language: ?string, units: array<string, array>, duplicates: string[]}
     */
    public static function read(string $contents, int $maxUnits): array
    {
        $dom = SafeXml::load($contents);
        $root = $dom->documentElement;

        if (! $root || $root->localName !== 'xliff') {
            throw new ImportException(__('This is not an XLIFF file.'));
        }

        if (! str_starts_with((string) $root->getAttribute('version'), '1.2')) {
            throw new ImportException(__('Only XLIFF 1.2 files can be imported. This file says version :version.', ['version' => $root->getAttribute('version') ?: '?']));
        }

        $xpath = new DOMXPath($dom);
        $files = $xpath->query('/*/*[local-name()="file"]');

        if ($files->length !== 1) {
            throw new ImportException(__('The file must contain exactly one document (<file>). Import each language on its own.'));
        }

        /** @var DOMElement $file */
        $file = $files->item(0);
        $nodes = $xpath->query('.//*[local-name()="trans-unit"]', $file);

        if ($nodes->length > $maxUnits) {
            throw new ImportException(__('The file has :count segments, more than the :max allowed in one import.', ['count' => $nodes->length, 'max' => $maxUnits]));
        }

        $units = [];
        $duplicates = [];

        foreach ($nodes as $tu) {
            $id = (string) $tu->getAttribute('id');

            if (array_key_exists($id, $units)) {
                $duplicates[] = $id;

                continue;
            }

            $target = null;
            foreach ($tu->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'target') {
                    $target = Markup::fromElement($child, $tags);
                    Markup::limit($id, $tags);
                    break;
                }
            }

            // A unit without a <target> has not been translated: the same as an empty one.
            $units[$id] = $target ?? [];
        }

        return [
            'stamp' => $file->getAttribute('original') ?: null,
            'language' => $file->getAttribute('target-language') ?: null,
            'units' => $units,
            'duplicates' => $duplicates,
        ];
    }
}
