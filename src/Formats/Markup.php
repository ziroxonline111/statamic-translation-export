<?php

namespace KareliaLabs\TranslationExport\Formats;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Writes and reads the content of one segment as XLIFF 1.2 inline markup:
 * text, <g id="1" ctype="bold">…</g> around marked text, and <x id="2" ctype="lb"/>
 * for line breaks and other inline nodes. The CSV format uses the same markup.
 */
final class Markup
{
    public const NS = 'urn:oasis:names:tc:xliff:document:1.2';

    public static function ctype(array $code): string
    {
        [$kind, $data] = $code;
        $type = (string) ($data['type'] ?? 'unknown');

        if ($kind === 'm') {
            return match ($type) {
                'bold' => 'bold',
                'italic' => 'italic',
                'underline' => 'underlined',
                'link' => 'link',
                default => 'x-'.self::slug($type),
            };
        }

        return match ($type) {
            'hardBreak' => 'lb',
            'image' => 'image',
            default => 'x-'.self::slug($type),
        };
    }

    private static function slug(string $type): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', preg_replace('/(?<!^)[A-Z]/', '-$0', $type))) ?: 'code';
    }

    public static function appendTo(DOMElement $parent, array $tokens, array $codes): void
    {
        $dom = $parent->ownerDocument;
        $stack = [$parent];

        foreach ($tokens as [$kind, $value]) {
            $current = end($stack);

            if ($kind === 't') {
                $current->appendChild($dom->createTextNode($value));
            } elseif ($kind === 'o') {
                $g = $dom->createElementNS(self::NS, 'g');
                $g->setAttribute('id', (string) $value);
                $g->setAttribute('ctype', self::ctype($codes[$value] ?? ['m', []]));
                $current->appendChild($g);
                $stack[] = $g;
            } elseif ($kind === 'c') {
                if (count($stack) > 1) {
                    array_pop($stack);
                }
            } else {
                $x = $dom->createElementNS(self::NS, 'x');
                $x->setAttribute('id', (string) $value);
                $x->setAttribute('ctype', self::ctype($codes[$value] ?? ['n', []]));
                $current->appendChild($x);
            }
        }
    }

    /** The same markup as a string, for a CSV cell. Carriage returns are written as &#13; so they survive. */
    public static function toString(array $tokens, array $codes): string
    {
        $out = '';

        foreach ($tokens as [$kind, $value]) {
            if ($kind === 't') {
                $out .= str_replace("\r", '&#13;', htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8'));
            } elseif ($kind === 'o') {
                $out .= '<g id="'.$value.'" ctype="'.self::ctype($codes[$value] ?? ['m', []]).'">';
            } elseif ($kind === 'c') {
                $out .= '</g>';
            } else {
                $out .= '<x id="'.$value.'" ctype="'.self::ctype($codes[$value] ?? ['n', []]).'"/>';
            }
        }

        return $out;
    }

    /** Reads the inline content of a <source> or <target> element. */
    public static function fromElement(DOMNode $element): array
    {
        $tokens = [];
        $pairs = [];
        self::read($element, $tokens, $pairs);

        return self::mergeText($tokens);
    }

    private static function read(DOMNode $node, array &$tokens, array &$pairs): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                // Also CDATA sections, which extend DOMText.
                $tokens[] = ['t', $child->data];

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $name = $child->localName;
            $id = self::number($child->getAttribute('id'));

            if ($name === 'g') {
                if ($id === null) {
                    self::read($child, $tokens, $pairs);

                    continue;
                }

                $tokens[] = ['o', $id];
                self::read($child, $tokens, $pairs);
                $tokens[] = ['c', $id];
            } elseif ($name === 'x') {
                if ($id !== null) {
                    $tokens[] = ['x', $id];
                }
            } elseif ($name === 'bx') {
                // A <g> that a translation tool split in two: <bx/> … <ex/>, paired by rid.
                if ($id !== null) {
                    $pairs[$child->getAttribute('rid') ?: $child->getAttribute('id')] = $id;
                    $tokens[] = ['o', $id];
                }
            } elseif ($name === 'ex') {
                $open = $pairs[$child->getAttribute('rid') ?: $child->getAttribute('id')] ?? $id;

                if ($open !== null) {
                    $tokens[] = ['c', $open];
                }
            } elseif (in_array($name, ['ph', 'bpt', 'ept', 'it'], true)) {
                // Native code written by another tool. It has no meaning here.
                continue;
            } else {
                // <mrk> segment markers and anything else: keep the text inside.
                self::read($child, $tokens, $pairs);
            }
        }
    }

    /** Reads a CSV cell. Text that is not valid markup, such as a bare "&", is read as plain text. */
    public static function fromString(string $markup): array
    {
        if (! str_contains($markup, '<') && ! str_contains($markup, '&')) {
            return $markup === '' ? [] : [['t', $markup]];
        }

        foreach ([$markup, self::lenient($markup)] as $attempt) {
            $element = SafeXml::fragment($attempt);

            if ($element) {
                return self::fromElement($element);
            }
        }

        return [['t', $markup]];
    }

    /** Escapes "&" and "<" that do not start an entity or one of our tags. */
    private static function lenient(string $markup): string
    {
        $markup = preg_replace('/&(?!(?:amp|lt|gt|quot|apos|#\d+|#x[0-9A-Fa-f]+);)/', '&amp;', $markup);

        return preg_replace('#<(?!/?(?:g|x|bx|ex|mrk|ph|bpt|ept|it)\b)#', '&lt;', $markup);
    }

    private static function number(string $id): ?int
    {
        return preg_match('/^\d{1,6}$/', $id) ? (int) $id : null;
    }

    private static function mergeText(array $tokens): array
    {
        $out = [];

        foreach ($tokens as $token) {
            $last = count($out) - 1;

            if ($token[0] === 't' && $last >= 0 && $out[$last][0] === 't') {
                $out[$last][1] .= $token[1];

                continue;
            }

            $out[] = $token;
        }

        return $out;
    }
}
