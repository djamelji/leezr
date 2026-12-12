<?php

namespace App\Core\DataExtract;

use Illuminate\Support\Facades\DB;

/**
 * ADR-966 (P1b-5) — generic projection of one tenant table into a CSV dataset : each output column is either a source
 * column copied as is, or [source column, mapper(value, row), other source columns the mapper reads]. The source columns it reads are derived from the same map,
 * so the dataset's column accounting (sourceColumns) can never drift from what is really exported.
 */
final class TableProjection
{
    /** @param  array<string, string|array{0: string, 1: callable, 2?: list<string>}>  $map  output column => source column | [source column, mapper] */
    public function __construct(public readonly string $table, public readonly array $map, public readonly array $order = ['id']) {}

    /** @return list<string> */
    public function columns(): array
    {
        return array_keys($this->map);
    }

    /** @return list<string> */
    public function sources(): array
    {
        return array_values(array_unique(array_merge(...array_map(fn ($m) => is_array($m) ? [$m[0], ...($m[2] ?? [])] : [$m], array_values($this->map)))));
    }

    /** @param  ?\Closure(\Illuminate\Database\Query\Builder): void  $where  a provider's own restriction (ADR-966.13 : never about the recipient) */
    public function rows(int $companyId, ?\Closure $where = null): \Generator
    {
        $q = DB::table($this->table)->where('company_id', $companyId);
        if ($where) {
            $where($q);
        }
        foreach ($this->order as $column) {
            $q->orderBy($column);
        }
        foreach ($q->cursor() as $row) {
            $out = [];
            foreach ($this->map as $column => $m) {
                $out[$column] = is_array($m) ? ($m[1])($row->{$m[0]}, $row) : $row->{$m};
            }
            yield $out;
        }
    }
}
