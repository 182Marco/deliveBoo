<?php

namespace App\Agent\Sql;

final class QueryResult
{
    /** @param list<array{name: string, type: string}> $columns  @param list<list<mixed>> $rows */
    public function __construct(
        public readonly array $columns,
        public readonly array $rows,
        public readonly bool $truncated,
        public readonly int $ms,
        public readonly float $planCost,
    ) {}

    public function toArray(): array
    {
        return ['columns' => $this->columns, 'rows' => $this->rows, 'row_count' => count($this->rows), 'truncated' => $this->truncated, 'ms' => $this->ms];
    }
}
