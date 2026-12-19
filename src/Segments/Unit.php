<?php

namespace KareliaLabs\TranslationExport\Segments;

use Normalizer;

/**
 * One translatable segment: a text, textarea or markdown value, or one text
 * block of a Bard field (a paragraph, heading, list item, quote or table cell).
 *
 * Kinds: "string" is a plain value, "block" is a Bard node whose inline content
 * is the segment, and "inline" is the whole value of an inline Bard field.
 */
final class Unit
{
    public function __construct(
        public readonly string $id,
        public readonly string $field,
        public readonly array $steps,
        public readonly string $kind,
        public readonly string $type,
        public readonly string $label,
        public readonly array $tokens,
        public readonly array $codes,
    ) {}

    public static function fromArray(string $id, array $data): self
    {
        return new self(
            $id,
            $data['field'],
            $data['steps'],
            $data['kind'],
            $data['type'],
            $data['label'],
            $data['tokens'] ?? [],
            self::codesFromArray($data['codes'] ?? []),
        );
    }

    public static function codesFromArray(array $codes): array
    {
        $out = [];
        foreach ($codes as $id => $code) {
            $out[(int) $id] = [$code[0], $code[1]];
        }

        return $out;
    }

    /** What the job record keeps for the unit. */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'steps' => $this->steps,
            'kind' => $this->kind,
            'type' => $this->type,
            'label' => $this->label,
            'hash' => $this->hash(),
            'codes' => $this->codes,
        ];
    }

    /** The content in a form where equal text compares equal: marks resolved, line endings and Unicode normalised. */
    public function canonical(): mixed
    {
        return self::canonicalOf($this->kind, $this->tokens, $this->codes);
    }

    public static function canonicalOf(string $kind, array $tokens, array $codes): mixed
    {
        if ($kind === 'string') {
            return self::normalize(trim(Inline::text($tokens)));
        }

        return self::sortKeys(self::normalizeNodes(Inline::nodes($tokens, $codes)));
    }

    public function hash(): string
    {
        return hash('sha256', json_encode($this->canonical(), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function hasText(): bool
    {
        return Inline::hasText($this->tokens);
    }

    public function words(): int
    {
        return count(preg_split('/[\s\x{00A0}]+/u', trim(Inline::text($this->tokens)), -1, PREG_SPLIT_NO_EMPTY));
    }

    public static function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        if (class_exists(Normalizer::class)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
        }

        return $text;
    }

    private static function normalizeNodes(array $nodes): array
    {
        foreach ($nodes as $i => $node) {
            if (isset($node['text']) && is_string($node['text'])) {
                $nodes[$i]['text'] = self::normalize($node['text']);
            }
        }

        return $nodes;
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => self::sortKeys($item), $value);
    }
}
