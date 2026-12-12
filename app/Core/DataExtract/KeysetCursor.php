<?php

namespace App\Core\DataExtract;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * ADR-974 (P1c-5.3) — keyset (« seek ») pagination, the engine primitive that replaces offset paging (`chunk()`) for
 * large reads. An offset page re-reads everything before it (quadratic : 333 s of SQL for 500 000 time entries at the
 * L baseline); a keyset page resumes strictly AFTER the last row read, in the full lexicographic order the caller declares.
 *
 * Contract (anything else is REFUSED, never silently approximated) :
 *  - $keys : the complete order, most significant first — ['column' => qualified SQL column, 'field' => attribute name
 *    in the result row (default : the part after the last « . »), 'desc' => bool, 'nullable' => bool] ;
 *  - the last key carries 'unique' => true : the caller declares that the whole tuple identifies ONE result row (an id
 *    is a valid tie-break only where it really is unique per result row — e.g. not the parent id of a one-to-many join) ;
 *  - the query brings its own filters (tenant scope included) and NO order, offset or union : the cursor owns the order ;
 *    a limit is honoured as a total cap ;
 *  - NULL ordering follows MySQL / MariaDB / SQLite (first in ascending, last in descending) — a nullable key on another
 *    driver is refused ; a NULL read on a key not declared nullable is refused (the declaration would be false).
 * Relations eager-loaded on an Eloquent query are loaded per batch (one grouped query per relation and batch, no N+1).
 *
 * Not a snapshot : rows inserted, deleted or re-keyed WHILE the walk runs may be seen or not (each row at most once
 * when its sort keys are immutable). The archive's temporal guarantees stay those of its manifest (ADR-974).
 */
final class KeysetCursor
{
    /**
     * @param  list<array{column: string, field?: string, desc?: bool, nullable?: bool, unique?: bool}>  $keys
     * @return \Generator<int, Collection> one batch (at most $size rows) per iteration
     */
    public static function batches(EloquentBuilder|QueryBuilder $query, array $keys, int $size = 500): \Generator
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $keys = self::validate($base, $keys, $size);
        $cap = $base->limit;
        $emitted = 0;
        $last = null;
        while (true) {
            $take = $cap === null ? $size : min($size, $cap - $emitted);
            if ($take <= 0) {
                return;
            }
            $page = clone $query;
            $pageBase = $page instanceof EloquentBuilder ? $page->getQuery() : $page;
            $pageBase->limit = null;
            if ($last !== null) {
                self::seek($page, $keys, $last);
            }
            foreach ($keys as $k) {
                $page->orderBy($k['column'], $k['desc'] ? 'desc' : 'asc');
            }
            $rows = $page->limit($take)->get();
            if ($rows->isEmpty()) {
                return;
            }
            yield $rows;
            $emitted += $rows->count();
            if ($rows->count() < $take) {
                return;
            }
            $next = self::position($rows->last(), $keys);
            if ($next === $last) { // a page must move the position : never loop on the same rows (e.g. a collation that equates distinct keys)
                throw new \LogicException('keyset cursor : a page did not advance the position');
            }
            $last = $next;
        }
    }

    /** Every row, one at a time (the batches above, flattened). */
    public static function each(EloquentBuilder|QueryBuilder $query, array $keys, int $size = 500): \Generator
    {
        foreach (self::batches($query, $keys, $size) as $batch) {
            foreach ($batch as $row) {
                yield $row;
            }
        }
    }

    private static function validate(QueryBuilder $base, array $keys, int $size): array
    {
        if ($size < 1 || $keys === []) {
            throw new \InvalidArgumentException('keyset cursor : a batch size ≥ 1 and at least one key are required');
        }
        if (! empty($base->orders) || $base->offset !== null || ! empty($base->unions)) {
            throw new \InvalidArgumentException('keyset cursor : the query must not carry its own order, offset or union');
        }
        $nullableAllowed = in_array($base->getConnection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true);
        $out = [];
        foreach (array_values($keys) as $i => $k) {
            if (! is_string($k['column'] ?? null) || $k['column'] === '') {
                throw new \InvalidArgumentException('keyset cursor : each key needs a column name (no raw expression)');
            }
            if (! empty($k['nullable']) && ! $nullableAllowed) {
                throw new \InvalidArgumentException('keyset cursor : nullable keys are only supported on mysql, mariadb and sqlite');
            }
            $out[] = ['column' => $k['column'], 'field' => $k['field'] ?? substr(strrchr('.'.$k['column'], '.'), 1),
                'desc' => ! empty($k['desc']), 'nullable' => ! empty($k['nullable'])];
            if (! empty($k['unique']) && $i !== count($keys) - 1) {
                throw new \InvalidArgumentException('keyset cursor : only the last key closes the unique tuple');
            }
        }
        if (empty(end($keys)['unique'])) {
            throw new \InvalidArgumentException('keyset cursor : the last key must be declared unique (the tuple identifies one row)');
        }

        return $out;
    }

    /** The sort values of the last row read. */
    private static function position(mixed $row, array $keys): array
    {
        $attributes = is_object($row) && method_exists($row, 'getAttributes') ? $row->getAttributes() : (array) $row;
        $values = [];
        foreach ($keys as $k) {
            if (! array_key_exists($k['field'], $attributes)) {
                throw new \LogicException("keyset cursor : the key field « {$k['field']} » is not in the selected columns");
            }
            $v = $attributes[$k['field']];
            if ($v === null && ! $k['nullable']) {
                throw new \LogicException("keyset cursor : NULL read on « {$k['column']} », which was not declared nullable");
            }
            $values[] = $v;
        }

        return $values;
    }

    /** Strictly after $last in the lexicographic order : OR over i of (keys before i equal AND key i beyond). */
    private static function seek(EloquentBuilder|QueryBuilder $page, array $keys, array $last): void
    {
        // a sargable bound on the leading key, implied by the condition below, so the range scan starts at the right place
        $lead = $keys[0];
        if ($last[0] !== null && ! $lead['nullable']) {
            $page->where($lead['column'], $lead['desc'] ? '<=' : '>=', $last[0]);
        }
        $page->where(function ($any) use ($keys, $last) {
            foreach ($keys as $i => $k) {
                $any->orWhere(function ($and) use ($keys, $last, $i, $k) {
                    for ($j = 0; $j < $i; $j++) {
                        $last[$j] === null ? $and->whereNull($keys[$j]['column']) : $and->where($keys[$j]['column'], '=', $last[$j]);
                    }
                    self::beyond($and, $k, $last[$i]);
                });
            }
        });
    }

    private static function beyond($q, array $k, mixed $v): void
    {
        $c = $k['column'];
        if (! $k['desc']) {
            $v === null ? $q->whereNotNull($c) : $q->where($c, '>', $v); // NULLs come first : nothing NULL lies beyond a value

            return;
        }
        if ($v === null) {
            $q->whereRaw('1 = 0'); // NULLs come last in descending order : nothing lies beyond a NULL on this key

            return;
        }
        $k['nullable'] ? $q->where(fn ($o) => $o->where($c, '<', $v)->orWhereNull($c)) : $q->where($c, '<', $v);
    }
}
