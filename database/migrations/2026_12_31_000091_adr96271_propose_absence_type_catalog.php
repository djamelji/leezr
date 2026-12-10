<?php

use App\Modules\Workforce\Absences\AbsencePolicyReview;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.71 (owner's decision 2026-12-10) — the coded reference list of absence types becomes a PROPOSAL of the Market
 * rule `workforce.absence_type_catalog`, PENDING : it exists for no one until the Platform validates and publishes it
 * through the existing circuit (four eyes, legal review). Nothing is published, applied or provisioned from it here ; the
 * coded list keeps provisioning meanwhile. proposed_by = 0 : the system (any validator may decide). Idempotent : a Market
 * with a pending or published version of the rule is skipped. `down()` withdraws only its own still-pending proposals.
 */
return new class extends Migration
{
    private const REFERENCE = 'Liste de référence historique Leezr (LeaveTypeSeeder), à relire — ADR-962.71';

    public function up(): void
    {
        if (! Schema::hasTable('market_rule_proposals') || ! Schema::hasTable('markets')) {
            return;
        }
        foreach (DB::table('markets')->pluck('key') as $market) {
            $types = LeaveTypeSeeder::typesForMarket((string) $market);
            if ($types === []) {
                continue;
            }
            $exists = DB::table('market_rule_proposals')->where(['market_key' => $market, 'domain' => 'workforce', 'rule_key' => 'absence_type_catalog'])
                ->whereIn('status', ['pending', 'published'])->exists()
                || DB::table('market_rule_sets')->where(['market_key' => $market, 'domain' => 'workforce', 'rule_key' => 'absence_type_catalog'])->exists();
            if ($exists) {
                continue;
            }
            $catalog = array_map(fn (array $t) => [
                'code' => $t['code'],
                'name' => $t['name'],
                'category' => AbsencePolicyReview::proposedCategory($t['code']),
                'accrual_mode' => $t['accrual_mode'],
                'legal_basis' => $t['legal_basis'] ?? null,
                'applicability' => match ($t['legal_basis'] ?? null) {
                    'statutory' => 'always',
                    'collective_agreement' => 'if_agreement',
                    default => 'optional',
                },
                'description' => $t['description'] ?? null,
            ], $types);
            DB::table('market_rule_proposals')->insert([
                'market_key' => $market, 'domain' => 'workforce', 'rule_key' => 'absence_type_catalog', 'scope' => 'national',
                'value' => json_encode(['types' => $catalog], JSON_UNESCAPED_UNICODE), 'articulation' => null,
                'effective_from' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(), 'reference' => self::REFERENCE, 'status' => 'pending', 'proposed_by' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('market_rule_proposals')) {
            DB::table('market_rule_proposals')->where(['rule_key' => 'absence_type_catalog', 'status' => 'pending', 'reference' => self::REFERENCE])->delete();
        }
    }
};
