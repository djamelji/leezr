<?php

namespace App\Core\DataExtract;

use Illuminate\Support\Facades\Schema;

/**
 * ADR-966 / P1c-4 — coverage of the Company archive, measured on the REAL schema (every migration) : which structures are
 * attached to a company, and for each one whether it is exported (completely or partially), a shared reference, kept for an
 * individual extraction, or excluded for good. Technical coverage (the engine exports it) and effective accessibility (a
 * default archive contains it : not locked by the exposure policy) are counted separately. No business knowledge here :
 * everything comes from the providers' DatasetDefinitions and config/data_extract.php.
 */
final class CoverageInventory
{
    /**
     * P1c-4 — the decision taken for EVERY column of a covered structure :
     *  exported        read by a dataset a default archive delivers ;
     *  conditional     read only by guarded datasets (confidential / sensitive, closed until the owner's exposure policy opens them) ;
     *  individual      the data of one person, for an individual extraction — never a company archive ;
     *  definitive      never in the archive, for its real nature : technical, secret, platform-internal, derived, or delivered elsewhere ;
     *  p1c5            deferred to P1c-5 (volumes : files beyond the current version) ;
     *  p1c6            deferred to P1c-6 (traceability of historical calculations : classified snapshots) ;
     *  pending         a provisional « pending_policy » exclusion : the column is not decided yet (makes the structure partial) ;
     *  undeclared      no dataset accounts for it (makes the structure partial).
     * The decision of an excluded column is read from the head of its reason (« P1c-6 : … », « individual : … », « pending_policy … ») :
     * a reason states WHY, its head classifies it.
     */
    public const DECISIONS = ['exported', 'conditional', 'individual', 'definitive', 'p1c5', 'p1c6', 'pending', 'undeclared'];

    public static function decisionOf(string $reason): string
    {
        $head = strtolower(ltrim($reason));

        return match (true) {
            str_starts_with($head, 'pending_policy') => 'pending',
            str_starts_with($head, 'p1c-5') => 'p1c5',
            str_starts_with($head, 'p1c-6') => 'p1c6',
            str_starts_with($head, 'individual') => 'individual',
            default => 'definitive',
        };
    }

    /**
     * Every column of a covered table with its decision (and the reasons given). A column read by several datasets is exported
     * as soon as one of them is open by default.
     *
     * @return array<string, array{decision: string, why: string}>
     */
    public static function columns(string $table): array
    {
        $readers = [];
        $why = [];
        foreach (self::covering()[$table] ?? [] as $d) {
            foreach ($d->sourceColumns[$table] ?? [] as $col) {
                $readers[$col][] = $d;
            }
            foreach ($d->excludedColumns[$table] ?? [] as $col => $reason) {
                $why[$col][] = $reason;
            }
        }
        $out = [];
        foreach (Schema::getColumnListing($table) as $col) {
            if (isset($readers[$col])) {
                $open = array_filter($readers[$col], fn (DatasetDefinition $d) => self::isOpen($d));
                $out[$col] = ['decision' => $open !== [] ? 'exported' : 'conditional', 'why' => implode(', ', array_map(fn ($d) => $d->key, $readers[$col]))];
            } elseif (isset($why[$col])) {
                // « exported by / decided by X » only delegates : without X's own decision, the column stays undeclared ; the
                // strongest provisional decision wins (one dataset still pending keeps the column undecided)
                $own = array_values(array_filter($why[$col], fn ($r) => ! self::isDelegation($r)));
                $decisions = array_map(fn ($r) => self::decisionOf($r), $own);
                $decision = $own === [] ? 'undeclared' : (in_array('pending', $decisions, true) ? 'pending' : $decisions[0]);
                $out[$col] = ['decision' => $decision, 'why' => implode(' | ', array_unique($own ?: $why[$col]))];
            } else {
                $out[$col] = ['decision' => 'undeclared', 'why' => ''];
            }
        }

        return $out;
    }

    /** a reason that only points to the dataset deciding the column */
    public static function isDelegation(string $reason): bool
    {
        return (bool) preg_match('/^(exported|decided|delivered) by /i', ltrim($reason));
    }

    /** a dataset a default archive delivers : not locked (or opened by the owner's policy) and not individual */
    public static function isOpen(DatasetDefinition $d): bool
    {
        return (! ExposurePolicy::isLocked($d) || ExposurePolicy::decision($d->key) !== null) && $d->scope !== 'individual';
    }

    /** @return array<string, string> tenant table → how it is attached (company_id, FK chain, or declared outside any FK) */
    public static function tenantTables(): array
    {
        $tables = array_map(fn ($t) => $t['name'], Schema::getTables());
        $tenant = [];
        foreach ($tables as $t) {
            if (Schema::hasColumn($t, 'company_id')) {
                $tenant[$t] = 'company_id';
            }
        }
        $fks = [];
        foreach ($tables as $t) {
            foreach (Schema::getForeignKeys($t) as $fk) {
                $fks[$t][] = [$fk['columns'][0] ?? '', $fk['foreign_table']];
            }
        }
        do {
            $added = 0;
            foreach ($fks as $t => $list) {
                foreach ($list as [$col, $ref]) {
                    if (! isset($tenant[$t]) && isset($tenant[$ref]) && $ref !== 'users') {
                        $tenant[$t] = "fk {$col}→{$ref}";
                        $added++;
                    }
                }
            }
        } while ($added);
        foreach (config('data_extract.tenant_outside_fk') as $t => $how) {
            $tenant[$t] ??= "outside fk : $how";
        }
        ksort($tenant);

        return $tenant;
    }

    /** @return array<string, list<DatasetDefinition>> table → datasets covering it */
    public static function covering(): array
    {
        $out = [];
        foreach (DataExtractRegistry::datasets() as $d) {
            foreach ($d->tables as $t) {
                $out[$t][] = $d;
            }
        }

        return $out;
    }

    /**
     * One status per structure (tenant tables + shared references) :
     * complete_accessible · complete_locked · partial · reference_pending · individual · definitive · backlog · pending_policy · unclassified.
     *
     * @return array<string, array{status: string, datasets: list<string>, missing: ?string}>
     */
    public static function structures(): array
    {
        $covering = self::covering();
        $partial = config('data_extract.partial');
        $notExported = config('data_extract.not_exported');
        $out = [];
        $universe = self::tenantTables() + array_map(fn () => 'shared reference', config('data_extract.references'));
        ksort($universe);
        foreach ($universe as $t => $how) {
            $datasets = $covering[$t] ?? [];
            if ($datasets !== []) {
                $open = array_filter($datasets, fn (DatasetDefinition $d) => self::isOpen($d));
                $status = isset($partial[$t]) || self::undecided($t) !== [] ? 'partial' : ($open !== [] ? 'complete_accessible' : 'complete_locked');
            } elseif (isset($notExported[$t])) {
                $status = $notExported[$t]['status'];
            } elseif (array_key_exists($t, config('data_extract.references'))) {
                $status = 'reference_pending';
            } else {
                $status = 'unclassified';
            }
            $out[$t] = ['status' => $status, 'datasets' => array_map(fn ($d) => $d->key, $datasets), 'missing' => $partial[$t] ?? null];
        }

        return $out;
    }

    /** @return list<string> the columns of a covered table still without a decision (undeclared, or a provisional pending_policy) */
    public static function undecided(string $table): array
    {
        return array_keys(array_filter(self::columns($table), fn ($d) => in_array($d['decision'], ['pending', 'undeclared'], true)));
    }

    /** @return array<string, mixed> the whole measure : structures, columns, technical coverage and effective accessibility */
    public static function report(): array
    {
        $structures = self::structures();
        $count = array_count_values(array_column($structures, 'status'));
        ksort($count);
        $columns = array_fill_keys(self::DECISIONS, 0);
        $partial = [];
        foreach ($structures as $t => $e) {
            if ($e['datasets'] === []) {
                continue;
            }
            foreach (self::columns($t) as $d) {
                $columns[$d['decision']]++;
            }
            if ($e['status'] === 'partial') {
                $partial[$t] = self::undecided($t) ?: ['(row level) '.($e['missing'] ?? '')];
            }
        }
        $complete = ($count['complete_accessible'] ?? 0) + ($count['complete_locked'] ?? 0);
        $companyData = count($structures) - ($count['definitive'] ?? 0);

        return ['universe' => count($structures), 'company_data' => $companyData, 'structures' => $count, 'columns' => $columns,
            'technical' => $complete, 'technical_rate' => round(100 * $complete / max(1, $companyData), 1),
            'accessible' => $count['complete_accessible'] ?? 0, 'accessible_rate' => round(100 * ($count['complete_accessible'] ?? 0) / max(1, $companyData), 1),
            'partial' => $partial];
    }

    /** @return array<string, int> */
    public static function counts(): array
    {
        $c = array_count_values(array_column(self::structures(), 'status'));
        ksort($c);

        return $c;
    }

    /**
     * Column-level gaps of a covered table, from the datasets that account for their columns : the columns no dataset reads,
     * with the reasons they give. Empty for a table only covered by a historical (frozen) dataset.
     *
     * @return array<string, string> column → reason(s)
     */
    public static function unreadColumns(string $table): array
    {
        $read = [];
        $why = [];
        foreach (self::covering()[$table] ?? [] as $d) {
            array_push($read, ...($d->sourceColumns[$table] ?? []));
            foreach ($d->excludedColumns[$table] ?? [] as $col => $reason) {
                $why[$col][] = $reason;
            }
        }
        $out = [];
        foreach (Schema::getColumnListing($table) as $col) {
            if (! in_array($col, $read, true)) {
                $out[$col] = implode(' | ', array_unique($why[$col] ?? ['(no dataset accounts for it)']));
            }
        }

        return $out;
    }
}
