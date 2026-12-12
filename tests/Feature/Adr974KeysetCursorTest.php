<?php

namespace Tests\Feature;

use App\Core\DataExtract\KeysetCursor;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Exports\TimeExportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ADR-974 (P1c-5.3, step A) — the keyset cursor walks EXACTLY the rows of the full ordered read : no duplicate, no
 * omission, same order, whatever the batch size, the ties, the NULLs, the direction, the join or the neighbour tenant ;
 * and it refuses every configuration it cannot honour. The time export pages by key instead of offset.
 */
class Adr974KeysetCursorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // TEMPORARY tables : no implicit commit on MySQL, so RefreshDatabase's transaction still isolates the test
        Schema::create('ks_probe', function (Blueprint $t) {
            $t->temporary();
            $t->id();
            $t->unsignedInteger('company_id');
            $t->date('day');
            $t->integer('slot')->nullable();
            $t->string('label');
        });
        Schema::create('ks_child', function (Blueprint $t) {
            $t->temporary();
            $t->id();
            $t->unsignedBigInteger('probe_id');
            $t->integer('rank');
        });
        mt_srand(974);
        $rows = [];
        foreach ([1, 2] as $company) {
            for ($i = 0; $i < 157; $i++) { // two tenants holding look-alike data
                $rows[] = ['company_id' => $company, 'day' => '2026-01-0'.mt_rand(1, 4), 'slot' => mt_rand(0, 5) === 0 ? null : mt_rand(1, 3), 'label' => 'r'.mt_rand(1, 9)];
            }
        }
        DB::table('ks_probe')->insert($rows);
        $children = [];
        foreach (DB::table('ks_probe')->pluck('id') as $id) {
            for ($r = 0; $r < $id % 3; $r++) {
                $children[] = ['probe_id' => $id, 'rank' => mt_rand(1, 2)];
            }
        }
        DB::table('ks_child')->insert($children);
    }

    private function walk($query, array $keys, int $size): array
    {
        $ids = [];
        foreach (KeysetCursor::batches($query, $keys, $size) as $batch) {
            $this->assertNotEmpty($batch, 'never an empty batch');
            $this->assertLessThanOrEqual($size, $batch->count());
            foreach ($batch as $row) {
                $ids[] = (int) ($row->cid ?? $row->id);
            }
        }

        return $ids;
    }

    public function test_every_order_every_batch_size_matches_the_full_ordered_read(): void
    {
        $orders = [
            'ties asc' => [['column' => 'day'], ['column' => 'label'], ['column' => 'id', 'unique' => true]],
            'nullable asc' => [['column' => 'slot', 'nullable' => true], ['column' => 'day'], ['column' => 'id', 'unique' => true]],
            'nullable desc' => [['column' => 'slot', 'nullable' => true, 'desc' => true], ['column' => 'day', 'desc' => true], ['column' => 'id', 'unique' => true]],
            'mixed' => [['column' => 'day', 'desc' => true], ['column' => 'slot', 'nullable' => true], ['column' => 'label', 'desc' => true], ['column' => 'id', 'desc' => true, 'unique' => true]],
        ];
        foreach ($orders as $name => $keys) {
            $reference = DB::table('ks_probe')->where('company_id', 1);
            foreach ($keys as $k) {
                $reference->orderBy($k['column'], empty($k['desc']) ? 'asc' : 'desc');
            }
            $expected = $reference->pluck('id')->map(fn ($v) => (int) $v)->all();
            $this->assertCount(157, $expected);
            foreach ([1, 2, 3, 7, 50, 156, 157, 158, 500] as $size) { // includes the last incomplete batch and the exact multiple
                $this->assertSame($expected, $this->walk(DB::table('ks_probe')->where('company_id', 1), $keys, $size), "$name / batch $size");
            }
        }
    }

    public function test_a_join_with_a_child_tie_break_walks_every_joined_row_once(): void
    {
        $q = fn () => DB::table('ks_child')->join('ks_probe as p', 'p.id', '=', 'ks_child.probe_id')->where('p.company_id', 2)
            ->select('ks_child.id as cid', 'ks_child.rank', 'p.day');
        $keys = [['column' => 'p.day', 'field' => 'day'], ['column' => 'ks_child.rank', 'field' => 'rank'], ['column' => 'ks_child.id', 'field' => 'cid', 'unique' => true]];
        $expected = $q()->orderBy('p.day')->orderBy('ks_child.rank')->orderBy('ks_child.id')->pluck('cid')->map(fn ($v) => (int) $v)->all();
        $this->assertNotEmpty($expected);
        foreach ([1, 4, 64] as $size) {
            $this->assertSame($expected, $this->walk($q(), $keys, $size));
        }
    }

    public function test_empty_set_cap_and_tenant_filter(): void
    {
        $keys = [['column' => 'day'], ['column' => 'id', 'unique' => true]];
        $this->assertSame([], $this->walk(DB::table('ks_probe')->where('company_id', 99), $keys, 10), 'an empty set yields no batch');
        $capped = $this->walk(DB::table('ks_probe')->where('company_id', 1)->limit(23), $keys, 10);
        $this->assertCount(23, $capped, 'a limit is a total cap across the batches');
        $this->assertSame(DB::table('ks_probe')->where('company_id', 1)->orderBy('day')->orderBy('id')->limit(23)->pluck('id')->map(fn ($v) => (int) $v)->all(), $capped);
        $mine = $this->walk(DB::table('ks_probe')->where('company_id', 2), $keys, 9);
        $this->assertSame(157, count(array_unique($mine)));
        $this->assertSame(0, DB::table('ks_probe')->whereIn('id', $mine)->where('company_id', '!=', 2)->count(), 'the walk never leaves the query filters');
    }

    public function test_a_page_is_a_bounded_number_of_queries_not_one_per_row(): void
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $this->walk(DB::table('ks_probe')->where('company_id', 1), [['column' => 'day'], ['column' => 'id', 'unique' => true]], 50);
        $this->assertSame(4, $count, '157 rows in batches of 50 : 4 page queries (50, 50, 50, 7)');
    }

    public function test_configurations_it_cannot_honour_are_refused(): void
    {
        $ok = [['column' => 'day'], ['column' => 'id', 'unique' => true]];
        $refused = [
            'own order' => fn () => KeysetCursor::batches(DB::table('ks_probe')->orderBy('label'), $ok)->current(),
            'offset' => fn () => KeysetCursor::batches(DB::table('ks_probe')->offset(3), $ok)->current(),
            'no unique tail' => fn () => KeysetCursor::batches(DB::table('ks_probe'), [['column' => 'day'], ['column' => 'id']])->current(),
            'unique not last' => fn () => KeysetCursor::batches(DB::table('ks_probe'), [['column' => 'id', 'unique' => true], ['column' => 'day']])->current(),
            'no key' => fn () => KeysetCursor::batches(DB::table('ks_probe'), [])->current(),
            'raw expression' => fn () => KeysetCursor::batches(DB::table('ks_probe'), [['column' => DB::raw('day'), 'unique' => true]])->current(),
            'batch size' => fn () => KeysetCursor::batches(DB::table('ks_probe'), $ok, 0)->current(),
        ];
        foreach ($refused as $name => $call) {
            try {
                $call();
                $this->fail("$name accepted");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // discovered while walking : the key not selected, a NULL on a key declared non-nullable
        foreach ([
            'field not selected' => fn () => iterator_to_array(KeysetCursor::batches(DB::table('ks_probe')->select('label'), $ok, 2)),
            'false non-null declaration' => fn () => iterator_to_array(KeysetCursor::batches(DB::table('ks_probe')->whereNull('slot'), [['column' => 'slot'], ['column' => 'id', 'unique' => true]], 1)),
        ] as $name => $call) {
            try {
                $call();
                $this->fail("$name accepted");
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_time_export_pages_by_key_and_keeps_every_row_once_in_the_business_order(): void
    {
        MarketRegistry::sync();
        $company = Company::create(['name' => 'Keyset Co', 'slug' => 'keyset-co', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $other = Company::create(['name' => 'Other Co', 'slug' => 'other-co', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $at = ['created_at' => now(), 'updated_at' => now()];
        $rows = [];
        foreach ([$company, $other] as $c) {
            $e = DB::table('workforce_employees')->insertGetId(['company_id' => $c->id, 'first_name' => 'Ana', 'last_name' => 'Key', 'employee_number' => 'K-'.$c->id, 'status' => 'active', 'hire_date' => '2025-01-01'] + $at);
            for ($i = 1; $i <= 1203; $i++) { // > 2 pages of 500, many rows sharing the same date AND the same clock-in
                $day = '2026-03-0'.(1 + $i % 3);
                $rows[] = ['company_id' => $c->id, 'employee_id' => $e, 'date' => $day, 'clock_in' => "$day 0".(8 + $i % 2).':00:00', 'clock_out' => "$day 17:00:00",
                    'status' => 'completed', 'total_worked_minutes' => $i, 'total_break_minutes' => 0] + $at; // worked minutes = the row's identity
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('workforce_time_entries')->insert($chunk);
        }
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $out = fopen('php://temp', 'w+');
        $n = (new TimeExportService($company, ['from' => '2026-01-01', 'to' => '2026-12-31'], [], codes: true))->writeCsv($out, 'entries', TimeExportService::COLUMNS['entries']);
        rewind($out);
        $lines = array_slice(array_filter(explode("\n", stream_get_contents($out))), 1);
        $this->assertSame(1203, $n);
        $this->assertCount(1203, $lines);
        $worked = array_map(fn ($l) => (int) str_getcsv($l, ';')[8], $lines);
        $this->assertSame(range(1, 1203), (function ($w) {
            sort($w);

            return $w;
        })($worked), 'every row exactly once, none from the other company');

        // the order is the historical business order (date, clock-in) closed by the id — deterministic
        $expected = TimeEntry::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('date')->orderBy('clock_in')->orderBy('id')->pluck('total_worked_minutes')->all();
        $this->assertSame($expected, $worked);
        $this->assertLessThanOrEqual(3 * 4, $count, '3 pages (500, 500, 203) : one page query + grouped relation loads each — no offset rescans, no N+1');
    }

    public function test_time_positions_without_any_position_fetches_no_time_entry(): void
    {
        MarketRegistry::sync();
        $company = Company::create(['name' => 'Geo Co', 'slug' => 'geo-co', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $at = ['created_at' => now(), 'updated_at' => now()];
        $e = DB::table('workforce_employees')->insertGetId(['company_id' => $company->id, 'first_name' => 'Geo', 'last_name' => 'Less', 'employee_number' => 'G-1', 'status' => 'active', 'hire_date' => '2025-01-01'] + $at);
        DB::table('workforce_time_entries')->insert(array_map(fn ($i) => ['company_id' => $company->id, 'employee_id' => $e, 'date' => '2026-03-01', 'clock_in' => '2026-03-01 08:00:00',
            'status' => 'completed', 'total_worked_minutes' => $i, 'total_break_minutes' => 0] + $at, range(1, 800)));

        $fetched = [];
        $replaying = false;
        DB::listen(function ($q) use (&$fetched, &$replaying) {
            if (! $replaying && str_starts_with(strtolower(ltrim($q->sql)), 'select') && str_contains($q->sql, 'workforce_time_entries')) {
                $replaying = true;
                $fetched[] = count(DB::connection($q->connectionName)->select($q->sql, $q->bindings)); // replayed : how many entry rows it brought back
                $replaying = false;
            }
        });
        $zipPath = tempnam(sys_get_temp_dir(), 'ks974');
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $sink = new \App\Core\DataExtract\ExtractSink($zip);
        $sink->holderId = 0;
        (\App\Modules\Workforce\Employees\Extract\TimePositionsExtract::datasets()[0]->produce)($company, $sink);
        $zip->close();
        @unlink($zipPath);

        $this->assertNotEmpty($fetched, 'the dataset does resolve its employees through the time entries');
        $this->assertSame(0, array_sum($fetched), 'no position : not one of the 800 time entries is loaded (it loaded them all)');
        $this->assertSame(0, $sink->files[0]['rows']);
    }
}
