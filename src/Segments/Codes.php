<?php

namespace KareliaLabs\TranslationExport\Segments;

/**
 * The inline codes of one segment: each opened mark (bold, a link) and each
 * standalone inline node (a line break, an image) gets a number, which is the
 * id of its <g> or <x> element in the exported file.
 *
 * The data behind a number (a link's address, an image's source) is kept in the
 * job record on the server and never read back from the returned file.
 */
final class Codes
{
    /** @var array<int, array{0: string, 1: array}> id => ['m', mark] or ['n', node] */
    private array $codes = [];

    private int $next = 1;

    /** @var array<int, true> source ids already used by the current segment */
    private array $used = [];

    /**
     * @param  array  $reuse  Codes of the source segment. A target segment reuses their
     *                        numbers for identical marks and nodes, in order, so that the
     *                        tags of the source and the target match in translation tools.
     */
    public function __construct(private array $reuse = [])
    {
        foreach ($reuse as $id => $code) {
            $this->codes[(int) $id] = $code;
            $this->next = max($this->next, (int) $id + 1);
        }
    }

    public function mark(array $mark): int
    {
        return $this->add('m', $mark);
    }

    public function node(array $node): int
    {
        return $this->add('n', $node);
    }

    private function add(string $kind, array $data): int
    {
        foreach ($this->reuse as $id => $code) {
            if (! isset($this->used[$id]) && $code[0] === $kind && $code[1] === $data) {
                $this->used[$id] = true;

                return (int) $id;
            }
        }

        $id = $this->next++;
        $this->codes[$id] = [$kind, $data];
        $this->used[$id] = true;

        return $id;
    }

    /** @return array<int, array{0: string, 1: array}> */
    public function all(): array
    {
        return $this->codes;
    }

    /** The codes that were not in the reused set. */
    public function added(): array
    {
        return array_diff_key($this->codes, $this->reuse);
    }
}
