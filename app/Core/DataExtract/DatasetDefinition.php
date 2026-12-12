<?php

namespace App\Core\DataExtract;

use Closure;

/**
 * P1a — one dataset of a module, declared (what it is, how sensitive, what it covers) and produced (rows written to the
 * archive through the sink). Columns are an explicit projection : a producer never writes « SELECT * ».
 */
final class DatasetDefinition
{
    public const SENSITIVITIES = ['standard', 'personal', 'confidential', 'sensitive'];

    public const FORMATS = ['csv', 'json', 'files'];

    /**
     * ADR-966.16 (P1c-2) — WHO the data is about, as the owning module reads it : the whole company (company-level data, or a
     * right the application grants on the whole company), a business perimeter (data about people that the application
     * shows within a perimeter : the dataset carries the module's « see everyone » rule), or one individual (never in a
     * company archive). Mandatory : an undeclared scope never means « the whole company » (refused at build, failed by the
     * invariant).
     */
    public const SCOPES = ['company', 'business_perimeter', 'individual'];

    /**
     * @param  string  $key  stable identifier, prefixed by the owning module : « {moduleKey}:{name} »
     * @param  int  $order  position in the archive (the historical order is kept : P1a changes nothing in the ZIP)
     * @param  list<string>  $paths  archive paths produced (patterns allowed : « workforce/time/entries_{year}.csv »)
     * @param  list<string>  $columns  stable column keys (contract of the format)
     * @param  list<string>  $tables  tenant tables covered (for the coverage invariant, P1b)
     * @param  ?string  $temporal  column allowing a period filter, null when the data has no time meaning
     * @param  ?string  $partition  null | 'year' — never imposed on data without a time meaning
     * @param  Closure(\App\Core\Models\Company, ExtractSink): void  $produce
     * @param  array<string, list<string>>  $sourceColumns  P1b — per covered table, the columns actually read (column-level coverage)
     * @param  array<string, array<string, string>>  $excludedColumns  P1b — per covered table, column → why it is not exported
     *                                                                 (technical id, tenant key, secret, pending_policy : …)
     * @param  ?Closure(callable(string): bool): bool  $perimeter  ADR-966.12 — the owning module's own « see everyone » rule : the
     *                                                             archive covers the whole company, so a permission held on a team
     *                                                             only never opens it (evaluated with the holder's permissions)
     * @param  ?Closure(\App\Core\Models\Company, int): list<int>  $selfScope  ADR-966.13 — the records the dataset withholds for this
     *                                                                         holder (« never about oneself ») : fingerprinted at the build,
     *                                                                         re-computed at download — a change since refuses the archive
     */
    public function __construct(
        public readonly string $key,
        public readonly int $order,
        public readonly string $format,
        public readonly array $paths,
        public readonly array $columns,
        public readonly string $sensitivity,
        public readonly array $tables,
        public readonly Closure $produce,
        public readonly int $schemaVersion = 1,
        public readonly ?string $permission = null,
        public readonly ?string $temporal = null,
        public readonly ?string $partition = null,
        public readonly bool $withFiles = false,
        public readonly array $sourceColumns = [],
        public readonly array $excludedColumns = [],
        public readonly ?Closure $perimeter = null,
        public readonly ?Closure $selfScope = null,
        public readonly ?string $scope = null,
        /** P1c-1 (ADR-966.19) — fn (Company): iterable<DocumentClaim> : the stored documents this dataset's domain produces ; they inherit its restrictions */
        public readonly ?Closure $documents = null,
        /**
         * P1c-3 (ADR-966.27) — declared type (ColumnType syntax) of each column, checked cell by cell against the archive. Key :
         * « column », several « a,b,c », or « file.csv#column » for one file of the dataset (overrides the dataset-wide type).
         */
        array $columnTypes = [],
        /**
         * P1c-3 — same keys => what the value refers to : « archive/path.csv#column » (a record another dataset exports), or
         * « internal:entity » (a record no dataset exports : the value only correlates rows). A reference never brings the data.
         */
        array $references = [],
    ) {
        if (! preg_match('/^[a-z0-9_.]+:[a-z0-9_]+$/', $key)) {
            throw new \InvalidArgumentException("Dataset key « $key » must be « moduleKey:name »");
        }
        if (! in_array($sensitivity, self::SENSITIVITIES, true) || ! in_array($format, self::FORMATS, true)) {
            throw new \InvalidArgumentException("Dataset « $key » : unknown sensitivity or format");
        }
        if ($scope !== null && ! in_array($scope, self::SCOPES, true)) {
            throw new \InvalidArgumentException("Dataset « $key » : unknown scope « $scope »");
        }
        if ($partition !== null && ($partition !== 'year' || $temporal === null)) {
            throw new \InvalidArgumentException("Dataset « $key » : a yearly partition needs a temporal column");
        }
        $this->columnTypes = self::expand($key, $columnTypes, $columns);
        $this->references = self::expand($key, $references, $columns);
        array_map([ColumnType::class, 'parse'], $this->columnTypes); // an unknown type fails at declaration
        foreach ($this->references as $target) {
            if (! preg_match('/^([a-z0-9_\/{}.-]+\.csv#[a-z0-9_]+(\[[a-z0-9_]+=@?[a-z0-9_]+\])?[!~]?|internal:[a-z0-9_]+)$/', $target)) {
                throw new \InvalidArgumentException("Dataset « $key » : reference « $target » must be « path.csv#column[qualifier=value|@column] » (« ! » : the target row may be withheld ; « ~ » : a soft reference, the target may have been deleted) or « internal:entity »");
            }
        }
    }

    /** @var array<string, string> expanded declarations : « column » or « file.csv#column » => type */
    public readonly array $columnTypes;

    /** @var array<string, string> expanded : « column » or « file.csv#column » => « path.csv#column » | « internal:entity » */
    public readonly array $references;

    private static function expand(string $key, array $declared, array $columns): array
    {
        $out = [];
        foreach ($declared as $k => $v) {
            foreach (array_map('trim', explode(',', $k)) as $one) {
                $column = str_contains($one, '#') ? substr($one, strpos($one, '#') + 1) : $one;
                if (! in_array($column, $columns, true)) {
                    throw new \InvalidArgumentException("Dataset « $key » : « $column » is not one of its columns");
                }
                if (isset($out[$one])) {
                    throw new \InvalidArgumentException("Dataset « $key » : « $one » declared twice");
                }
                $out[$one] = $v;
            }
        }

        return $out;
    }

    /** the declaration that applies to a column of one file : the file's own, else the dataset-wide one */
    private function lookup(array $declared, string $path, string $column): ?string
    {
        foreach ($declared as $k => $v) {
            if (str_contains($k, '#') && substr($k, strpos($k, '#') + 1) === $column) {
                $file = strstr($k, '#', true);
                if ($path === $file || str_ends_with($path, '/'.$file) || self::matches($file, $path)) {
                    return $v;
                }
            }
        }

        return $declared[$column] ?? null;
    }

    /** « time/leaves_{year}.csv » matches « workforce/time/leaves_2026.csv » */
    private static function matches(string $pattern, string $path): bool
    {
        return (bool) preg_match('#(^|/)'.str_replace('\\{year\\}', '\d{4}', preg_quote($pattern, '#')).'$#', $path);
    }

    public function typeOf(string $path, string $column): ?string
    {
        return $this->lookup($this->columnTypes, $path, $column);
    }

    public function referenceOf(string $path, string $column): ?string
    {
        return $this->lookup($this->references, $path, $column);
    }

    /**
     * P1c-3 bis — the relation a column carries : target, cardinality (a list column refers to several records), optional
     * (an empty cell refers to nothing), and whether the target is in THIS archive (null when no archive is known).
     *
     * @param  ?callable(string): bool  $inArchive  « path.csv » pattern => present in the archive
     */
    public function relationOf(string $path, string $column, ?callable $inArchive = null): ?array
    {
        $target = $this->referenceOf($path, $column);
        if ($target === null) {
            return null;
        }
        $type = ColumnType::parse((string) $this->typeOf($path, $column));
        $internal = str_starts_with($target, 'internal:');
        $file = $internal ? null : strstr($target, '#', true);
        $where = null;
        $resolves = match (substr($target, -1)) {
            '!' => 'unless_withheld', '~' => 'unless_deleted', default => 'always'
        };
        $target = rtrim($target, '!~');
        if (preg_match('/^(.*)\[([a-z0-9_]+)=(@?)([a-z0-9_]+)\]$/', $target, $q)) {
            // the target key is unique only together with a qualifier : a constant, or the value of a column of the same row
            [$target, $where] = [$q[1], [$q[2] => $q[3] === '@' ? ['column' => $q[4]] : $q[4]]];
        }

        return [
            'target' => $internal ? null : $target,
            'where' => $where,
            'entity' => $internal ? substr($target, 9) : null,
            'cardinality' => $type['type'] === 'identifier_list' ? 'many_to_many' : 'many_to_one',
            'optional' => $type['nullable'],
            'target_exported' => ! $internal,
            'target_in_archive' => $internal ? false : ($inArchive ? $inArchive($file) : null),
            // always : every value is a row of the target when it is in the archive ; unless_withheld : the target row may have been
            // withheld from this recipient (counted in the exclusions) ; unless_deleted : a soft reference (no foreign key, by design)
            // may name a record deleted since — the key stays as recorded, the application shows it « invalid »
            'resolves' => $internal ? null : $resolves,
        ];
    }

    /** « workforce/time/leaves_{year}.csv » is any yearly file of that name */
    public static function pathMatches(string $pattern, string $path): bool
    {
        return $pattern === $path || self::matches($pattern, $path) && substr_count($pattern, '/') === substr_count($path, '/');
    }

    /** P1c-3 — columns of the dataset that no declaration types (dataset-wide or for a file) : must be none */
    public function undeclaredColumns(): array
    {
        $typed = array_map(fn ($k) => str_contains($k, '#') ? substr($k, strpos($k, '#') + 1) : $k, array_keys($this->columnTypes));

        return array_values(array_diff(array_unique($this->columns), $typed));
    }

    /**
     * P1c-3 — the contract v2 description of the columns of ONE file, in header order : stable key, declared type (or
     * « undeclared », never guessed), reference.
     *
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    public function fileColumnDescriptors(string $path, array $keys, ?callable $inArchive = null): array
    {
        return array_map(function (string $c) use ($path, $inArchive) {
            $type = $this->typeOf($path, $c);
            $relation = $this->relationOf($path, $c, $inArchive);

            return ['key' => $c] + ($type !== null ? ColumnType::describe($type) : ['type' => 'undeclared'])
                + ($relation !== null ? array_filter(['references' => $relation['target'], 'relation' => array_filter($relation, fn ($v) => $v !== null)], fn ($v) => $v !== null) : []);
        }, $keys);
    }

    /** P1b — a dataset accounting for every column of its tables (exported or excluded with a reason). */
    public function accountsForColumns(): bool
    {
        return $this->sourceColumns !== [];
    }

    public function module(): string
    {
        return strstr($this->key, ':', true);
    }

    /** The historical part name (manifest `errors[].part`), kept identical. */
    public function part(): string
    {
        return substr($this->key, strpos($this->key, ':') + 1);
    }
}
