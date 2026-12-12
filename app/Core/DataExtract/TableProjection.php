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

    /** @var array<string, array<string, bool>> table => column => nullable */
    private static array $nullable = [];

    /** The declared order closed by the row id (unique), each key's nullability read from the schema (never assumed). */
    private function keys(): array
    {
        $nullable = self::$nullable[$this->table] ??= array_column(array_map(fn ($c) => [$c['name'], (bool) $c['nullable']], \Illuminate\Support\Facades\Schema::getColumns($this->table)), 1, 0);
        $order = $this->order;
        if (end($order) !== 'id') {
            $order[] = 'id';
        }
        $keys = [];
        foreach (array_values($order) as $i => $column) {
            $keys[] = ['column' => "{$this->table}.$column", 'field' => $column, 'nullable' => $nullable[$column] ?? true] + ($i === count($order) - 1 ? ['unique' => true] : []);
        }

        return $keys;
    }

    /** @param  ?\Closure(\Illuminate\Database\Query\Builder): void  $where  a provider's own restriction (ADR-966.13 : never about the recipient) */
    public function rows(int $companyId, ?\Closure $where = null): \Generator
    {
        $q = DB::table($this->table)->where('company_id', $companyId);
        if ($where) {
            $where($q);
        }
        // ADR-974 (P1c-5.3) : keyset pages of 1000 in the declared order closed by the id — a PDO cursor() on MySQL buffers the
        // WHOLE result client-side (130 MB for workforce:time_details at the L baseline)
        foreach (KeysetCursor::each($q, $this->keys(), 1000) as $row) {
            $out = [];
            foreach ($this->map as $column => $m) {
                $out[$column] = is_array($m) ? ($m[1])($row->{$m[0]}, $row) : $row->{$m};
            }
            yield $out;
        }
    }
}
