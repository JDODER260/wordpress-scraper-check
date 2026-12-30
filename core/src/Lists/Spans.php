<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

/**
 * A pile of address ranges, joined up.
 *
 * It holds half a million of them inside PHP's usual 128 MB, so a range isn't an array of its own: it is one
 * entry, first number => last number.
 */
final class Spans
{
    /** @var array<int, int> */
    private array $rows = [];

    public function add(int $first, int $last): void
    {
        if (!isset($this->rows[$first]) || $this->rows[$first] < $last) {
            $this->rows[$first] = $last;
        }
    }

    public function addAll(self $others): void
    {
        foreach ($others->rows as $first => $last) {
            $this->add($first, $last);
        }
    }

    /**
     * In order, with the ones that touch or overlap made one.
     */
    public function join(): void
    {
        ksort($this->rows, SORT_NUMERIC);
        $begin = null;
        foreach ($this->rows as $first => $last) {
            $end = $begin === null ? null : $this->rows[$begin];
            if ($end !== null && ($end === PHP_INT_MAX || $first <= $end + 1)) {
                $this->rows[$begin] = max($end, $last);
                unset($this->rows[$first]);
            } else {
                $begin = $first;
            }
        }
    }

    /**
     * @return array<int, int> first => last
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public function count(): int
    {
        return count($this->rows);
    }
}
