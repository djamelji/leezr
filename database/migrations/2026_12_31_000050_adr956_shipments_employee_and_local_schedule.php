<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-956 (lot D) — 1. a shipment is assigned to a PERSON (employee, with or without an account) : additive column,
 * existing assignments linked to the employee of the assigned account when there is one. 2. `scheduled_at` becomes a
 * real instant (UTC) : it was stored AS TYPED (the company's wall clock) and read as UTC. Existing values are converted
 * from the company's zone (its Market's) to UTC ; `down()` converts them back. Reversible, no row deleted.
 * Only values TYPED in the form are wall clock : the form sends minutes (seconds = 0). A value with seconds came from
 * code (`now()`, seeders) and is already an instant → left untouched, in both directions (same rule, exact round trip).
 * See docs/bmad/RUNBOOK-956-SCHEDULED-AT.md (read-only PROD audit, dry-run) before any PROD promotion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $t) {
            $t->unsignedBigInteger('assigned_employee_id')->nullable()->after('assigned_to_user_id');
            $t->index(['company_id', 'assigned_employee_id']);
        });

        DB::table('shipments')->whereNotNull('assigned_to_user_id')->orderBy('id')->each(function ($s) {
            $employeeId = DB::table('workforce_employees')->where('company_id', $s->company_id)->where('user_id', $s->assigned_to_user_id)->value('id');
            if ($employeeId) {
                DB::table('shipments')->where('id', $s->id)->update(['assigned_employee_id' => $employeeId]);
            }
        });

        $this->convert(fn (string $value, string $zone) => Carbon::parse($value, $zone)->utc());
    }

    public function down(): void
    {
        $this->convert(fn (string $value, string $zone) => Carbon::parse($value, 'UTC')->setTimezone($zone));

        Schema::table('shipments', function (Blueprint $t) {
            $t->dropIndex(['company_id', 'assigned_employee_id']);
            $t->dropColumn('assigned_employee_id');
        });
    }

    private function convert(callable $to): void
    {
        $zones = [];
        DB::table('shipments')->whereNotNull('scheduled_at')->orderBy('id')->each(function ($s) use (&$zones, $to) {
            if (substr((string) $s->scheduled_at, 17, 2) !== '00') {
                return; // not typed in the form : already an instant
            }
            $zone = $zones[$s->company_id] ??= (DB::table('companies')->join('markets', 'markets.key', '=', 'companies.market_key')
                ->where('companies.id', $s->company_id)->value('markets.timezone') ?: 'UTC');
            if ($zone === 'UTC') {
                return;
            }
            DB::table('shipments')->where('id', $s->id)->update(['scheduled_at' => $to((string) $s->scheduled_at, $zone)->format('Y-m-d H:i:s')]);
        });
    }
};
