<?php

namespace Tests\Feature;

use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\Models\Company;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ADR-966 / P1b — coverage invariant of the Company data archive. Reads the REAL schema (all migrations), finds every
 * structure attached to a company (company_id, FK chain to such a table, or declared outside any FK), and requires each to be
 * covered by a provider's DatasetDefinition::tables or classified in config/data_extract.php (not_exported). No count is
 * frozen : a new tenant table, from any module, fails here until it is exported or classified with a reason.
 */
class DataExtractCoverageInvariantTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    /** @return array<string, string> tenant table → how it is attached */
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

    /** @return array<string, list<string>> table → dataset keys covering it */
    private function covered(): array
    {
        $out = [];
        foreach (DataExtractRegistry::datasets() as $d) {
            foreach ($d->tables as $t) {
                $out[$t][] = $d->key;
            }
        }

        return $out;
    }

    public function test_every_tenant_structure_is_exported_or_classified_with_a_reason(): void
    {
        $covered = $this->covered();
        $notExported = config('data_extract.not_exported');
        $unclassified = [];
        foreach (self::tenantTables() as $t => $how) {
            if (! isset($covered[$t]) && ! isset($notExported[$t])) {
                $unclassified[] = "$t ($how)";
            }
        }
        $this->assertSame([], $unclassified, "Tenant structures neither exported by a DataExtractProvider nor classified in config/data_extract.php (not_exported) :\n- ".implode("\n- ", $unclassified));
    }

    public function test_the_classification_is_consistent(): void
    {
        $covered = $this->covered();
        $tenant = self::tenantTables();
        $tables = array_map(fn ($t) => $t['name'], Schema::getTables());
        foreach (config('data_extract.not_exported') as $t => $entry) {
            $this->assertContains($t, $tables, "not_exported.$t : the table no longer exists — remove the entry");
            $this->assertArrayNotHasKey($t, $covered, "$t is exported by ".implode(', ', $covered[$t] ?? []).' : remove it from not_exported');
            $this->assertContains($entry['status'], ['definitive', 'backlog', 'pending_policy', 'individual'], "not_exported.$t : status");
            if ($entry['status'] === 'individual') { // ADR-966.15 : personal data of ONE person, for an individual extraction — never a company archive
                $this->assertSame('personal', $entry['category'], "not_exported.$t : an individual-scope structure holds personal data");
            }
            $this->assertNotEmpty($entry['reason'], "not_exported.$t : a reason is mandatory");
            $this->assertNotEmpty($entry['owner'], "not_exported.$t : a functional owner is mandatory");
            if ($entry['status'] === 'definitive') {
                $this->assertContains($entry['category'], ['technical', 'secret', 'platform_internal'], "not_exported.$t : only technical, secret or platform data may be excluded for good");
            }
        }
        foreach (config('data_extract.partial') as $t => $missing) {
            $this->assertArrayHasKey($t, $covered, "partial.$t : only an exported table can be partial");
            $this->assertNotEmpty($missing, "partial.$t : list what is still missing");
        }
        foreach ($covered as $t => $keys) {
            $this->assertContains($t, $tables, implode(', ', $keys)." declares the unknown table $t");
            $this->assertArrayHasKey($t, $tenant + array_flip(array_keys(config('data_extract.references'))), "$t is exported but not attached to a company");
        }
    }

    /** Historical P1a datasets (frozen format, partial by nature) ; every OTHER dataset must account for each column. */
    private const HISTORICAL = ['core.settings:company', 'core.members:members', 'workforce:employees', 'workforce:contracts', 'workforce:time',
        'logistics_shipments:shipments', 'core.billing:billing', 'core.audit:audit', 'core.documents:documents'];

    public function test_every_new_dataset_accounts_for_every_column_of_its_tables(): void
    {
        foreach (DataExtractRegistry::datasets() as $d) {
            if (in_array($d->key, self::HISTORICAL, true)) {
                continue;
            }
            $this->assertTrue($d->accountsForColumns(), "{$d->key} : declare sourceColumns / excludedColumns (column-level coverage)");
            foreach ($d->tables as $t) {
                $read = $d->sourceColumns[$t] ?? [];
                $excluded = $d->excludedColumns[$t] ?? [];
                $this->assertNotSame([], $read, "{$d->key} : no column of $t is read");
                $this->assertSame([], array_values(array_intersect($read, array_keys($excluded))), "{$d->key} : $t columns both read and excluded");
                $schema = Schema::getColumnListing($t);
                $accounted = array_merge($read, array_keys($excluded));
                $this->assertSame([], array_values(array_diff($schema, $accounted)), "{$d->key} : columns of $t neither exported nor excluded with a reason");
                $this->assertSame([], array_values(array_diff($accounted, $schema)), "{$d->key} : $t has no such column");
                foreach ($excluded as $col => $why) {
                    $this->assertNotEmpty(trim($why), "{$d->key} : $t.$col excluded without a reason");
                }
            }
        }
    }

    /**
     * ADR-966.16 (P1c-2) — every dataset declares WHOM its data is about ; an undeclared scope never means the whole company.
     * A business perimeter carries the owning module's « see everyone » rule ; a « company » dataset of personal data or
     * more is justified in config/data_extract.php (company_scope) — the audited matrix.
     */
    public function test_every_dataset_declares_its_scope(): void
    {
        $justified = config('data_extract.company_scope');
        $keys = [];
        foreach (DataExtractRegistry::datasets() as $d) {
            $keys[$d->key] = $d->scope;
            $this->assertContains($d->scope, DatasetDefinition::SCOPES, "{$d->key} : scope not declared");
            if ($d->scope === 'business_perimeter') {
                $this->assertNotNull($d->perimeter, "{$d->key} : a business perimeter needs the owning module's « see everyone » rule");
            }
            if ($d->scope === 'company') {
                $this->assertNull($d->perimeter, "{$d->key} : a company dataset has no perimeter — declare business_perimeter");
                if ($d->sensitivity !== 'standard') {
                    $this->assertNotEmpty($justified[$d->key] ?? null, "{$d->key} : {$d->sensitivity} data on the whole company must be justified in data_extract.company_scope");
                }
            }
            if ($d->scope === 'individual') {
                $this->assertSame(ExposurePolicy::INDIVIDUAL, ExposurePolicy::refusal($d, new Company, null), "{$d->key} : never in a company archive");
            }
        }
        foreach (array_keys($justified) as $k) {
            $this->assertSame('company', $keys[$k] ?? null, "company_scope.$k : not a registered company-scope dataset");
        }
    }
}
