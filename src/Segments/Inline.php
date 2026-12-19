<?php

namespace KareliaLabs\TranslationExport\Segments;

/**
 * Converts the inline content of a Bard text block (ProseMirror text nodes with
 * marks, line breaks and other inline nodes) to tokens and back.
 *
 * Tokens: ['t', text], ['o', id] opens a mark, ['c', id] closes it, and
 * ['x', id] is a standalone inline node. Marks are nested in the order each
 * text node lists them, so every node gets back exactly the marks it had.
 */
final class Inline
{
    public static function tokenize(array $nodes, Codes $codes): array
    {
        $tokens = [];
        $stack = [];

        foreach ($nodes as $node) {
            if (! is_array($node) || ! isset($node['type'])) {
                continue;
            }

            $marks = array_values(array_filter((array) ($node['marks'] ?? []), 'is_array'));

            $keep = 0;
            while ($keep < count($stack) && $keep < count($marks) && $stack[$keep][0] === $marks[$keep]) {
                $keep++;
            }

            for ($i = count($stack) - 1; $i >= $keep; $i--) {
                $tokens[] = ['c', $stack[$i][1]];
                array_pop($stack);
            }

            for ($i = $keep; $i < count($marks); $i++) {
                $id = $codes->mark($marks[$i]);
                $tokens[] = ['o', $id];
                $stack[] = [$marks[$i], $id];
            }

            if ($node['type'] === 'text') {
                $tokens[] = ['t', (string) ($node['text'] ?? '')];
            } else {
                $bare = $node;
                unset($bare['marks']);
                $tokens[] = ['x', $codes->node($bare)];
            }
        }

        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $tokens[] = ['c', $stack[$i][1]];
        }

        return $tokens;
    }

    /**
     * Builds inline nodes from tokens. Unknown numbers are dropped and reported
     * in $problems; their text is kept.
     */
    public static function nodes(array $tokens, array $codes, array &$problems = []): array
    {
        $nodes = [];
        $stack = [];

        foreach ($tokens as [$kind, $value]) {
            if ($kind === 'o') {
                $code = $codes[$value] ?? null;

                if (! $code || $code[0] !== 'm') {
                    $problems[] = ['unknown', $value];
                }

                $stack[] = [$value, $code && $code[0] === 'm' ? $code[1] : null];

                continue;
            }

            if ($kind === 'c') {
                for ($i = count($stack) - 1; $i >= 0; $i--) {
                    if ($stack[$i][0] === $value) {
                        array_splice($stack, $i, 1);
                        break;
                    }
                }

                continue;
            }

            $marks = self::active($stack);

            if ($kind === 't') {
                if ($value === '') {
                    continue;
                }

                $last = count($nodes) - 1;

                if ($last >= 0 && $nodes[$last]['type'] === 'text' && ($nodes[$last]['marks'] ?? []) === $marks) {
                    $nodes[$last]['text'] .= $value;

                    continue;
                }

                $nodes[] = $marks
                    ? ['type' => 'text', 'marks' => $marks, 'text' => $value]
                    : ['type' => 'text', 'text' => $value];

                continue;
            }

            $code = $codes[$value] ?? null;

            if (! $code || $code[0] !== 'n') {
                $problems[] = ['unknown', $value];

                continue;
            }

            $nodes[] = self::withMarks($code[1], $marks);
        }

        return $nodes;
    }

    /** The marks in effect, outermost first, one per mark type. */
    private static function active(array $stack): array
    {
        $marks = [];
        $types = [];

        foreach ($stack as [, $mark]) {
            if ($mark === null || isset($types[$mark['type'] ?? ''])) {
                continue;
            }

            $types[$mark['type'] ?? ''] = true;
            $marks[] = $mark;
        }

        return $marks;
    }

    /** Puts marks on an inline node where ProseMirror writes them: after attrs and content. */
    private static function withMarks(array $node, array $marks): array
    {
        if (! $marks) {
            return $node;
        }

        $out = [];
        foreach ($node as $key => $value) {
            if ($key === 'text') {
                $out['marks'] = $marks;
            }
            $out[$key] = $value;
        }

        $out['marks'] ??= $marks;

        return $out;
    }

    /** True when the tokens hold some text that is not only white space. */
    public static function hasText(array $tokens): bool
    {
        foreach ($tokens as [$kind, $value]) {
            if ($kind === 't' && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /** The text alone, for word counts and previews. */
    public static function text(array $tokens): string
    {
        $text = '';
        foreach ($tokens as [$kind, $value]) {
            if ($kind === 't') {
                $text .= $value;
            }
        }

        return $text;
    }

    /** Ids of standalone codes, for spotting dropped line breaks and images. */
    public static function standalone(array $tokens): array
    {
        $ids = [];
        foreach ($tokens as [$kind, $value]) {
            if ($kind === 'x') {
                $ids[] = $value;
            }
        }

        return $ids;
    }
}
