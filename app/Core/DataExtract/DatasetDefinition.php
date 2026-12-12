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
        /** P1c-3 (ADR-966.27) — column key => declared type (ColumnType syntax), checked cell by cell against the archive */
        public readonly array $columnTypes = [],
        /** P1c-3 (ADR-966.27) — column key => « dataset key.column » it refers to (a reference never brings the referenced data) */
        public readonly array $references = [],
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
        foreach ([...array_keys($columnTypes), ...array_keys($references)] as $column) {
            if (! in_array($column, $columns, true)) {
                throw new \InvalidArgumentException("Dataset « $key » : « $column » is not one of its columns");
            }
        }
        array_map([ColumnType::class, 'parse'], $columnTypes); // an unknown type fails at declaration
    }

    /**
     * P1c-3 (ADR-966.27) — the contract v2 description of each column : its stable key, then its declared type, or
     * « undeclared » (never guessed). The CSV header carries translated labels in the same order.
     *
     * @return list<array<string, mixed>>
     */
    public function columnDescriptors(): array
    {
        return array_map(fn (string $c) => ['key' => $c] + (isset($this->columnTypes[$c]) ? ColumnType::describe($this->columnTypes[$c]) : ['type' => 'undeclared'])
            + (isset($this->references[$c]) ? ['references' => $this->references[$c]] : []), array_values(array_unique($this->columns)));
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
