<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleReviewStatus;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-945 — the labour code import operated from Platform : simulation first (nothing written), then import of
 * proposals « to review » after a JSON backup of the Market's rule versions ; never a validation, audited.
 */
class Adr945LawImportTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::firstOrCreate(['key' => $key], ['name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    public function test_simulate_then_import_proposals_to_review_with_a_backup(): void
    {
        Storage::fake('local');
        $this->presenceCompany();
        $exit = ['dismissal_indemnity_legal', 'dismissal_notice_min', 'notice_indemnity', 'paid_leave_indemnity', 'end_of_fixed_term_indemnity', 'compensatory_rest_indemnity', 'exit_documents'];
        $this->assertSame(0, MarketRuleSet::where('market_key', 'FR')->whereIn('rule_key', $exit)->count());
        $op = $this->operator(['manage_markets'], 'markets945');
        $viewer = $this->operator(['view_markets'], 'viewer945');
        $base = '/api/platform/markets/FR/law-import';

        $this->actingAs($viewer, 'platform')->postJson("$base/simulate")->assertForbidden();
        $this->actingAs($op, 'platform')->postJson($base, ['simulation_run_id' => 999])->assertStatus(422); // never without a simulation
        $sim = $this->actingAs($op, 'platform')->postJson("$base/simulate")->assertOk()->json('run');
        $this->assertSame('simulated', $sim['status']);
        $this->assertStringStartsWith('snapshot:', $sim['source']);
        $this->assertSame('to_create', collect($sim['rules'])->firstWhere('rule_key', 'exit_documents')['outcome']);
        $this->assertSame(0, MarketRuleSet::where('market_key', 'FR')->whereIn('rule_key', $exit)->count(), 'a simulation writes nothing');

        $run = $this->actingAs($op, 'platform')->postJson($base, ['simulation_run_id' => $sim['id'], 'rules' => $exit])->assertOk()->json('run');
        $this->assertEqualsCanonicalizing($exit, array_column($run['rules'], 'rule_key'), 'only the selection');
        $this->assertSame(0, MarketRuleSet::where('market_key', 'FR')->where('rule_key', 'night_work_window')->count(), 'a rule not selected is not imported');
        $this->assertSame('succeeded', $run['status']);
        Storage::disk('local')->assertExists($run['backup']['path']);
        $rows = MarketRuleSet::where('market_key', 'FR')->whereIn('rule_key', $exit)->get();
        $this->assertCount(7, $rows, 'the seven exit rules proposed');
        $this->assertSame([RuleReviewStatus::TO_REVIEW], $rows->map->effectiveReviewStatus()->unique()->values()->all(), 'never validated by the import');
        $this->assertSame(['official'], $rows->pluck('source')->unique()->values()->all());
        // the same simulation cannot be replayed ; a new import is idempotent (confirmed, nothing written)
        $this->actingAs($op, 'platform')->postJson($base, ['simulation_run_id' => $sim['id']])->assertStatus(422);
        $sim2 = $this->actingAs($op, 'platform')->postJson("$base/simulate")->assertOk()->json('run');
        $this->assertSame('confirmed', collect($sim2['rules'])->firstWhere('rule_key', 'exit_documents')['outcome']);
        $this->assertSame('to_create', collect($sim2['rules'])->firstWhere('rule_key', 'night_work_window')['outcome']);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'market_law.imported']);
        $this->assertSame(2, ConventionSyncRun::where('source', 'law')->where('status', 'simulated')->count());
    }

    /** ADR-946 — the operator who imported a version is its author : never its legal reviewer (separation kept) */
    public function test_the_importer_never_reviews_an_imported_version_and_the_reviewer_sees_its_sources(): void
    {
        Storage::fake('local');
        $this->presenceCompany();
        $op = $this->operator(['manage_markets', 'review_market_rules_legal'], 'importer946');
        $reviewer = $this->operator(['view_markets', 'review_market_rules_legal'], 'reviewer946');
        $base = '/api/platform/markets/FR/law-import';
        $sim = $this->actingAs($op, 'platform')->postJson("$base/simulate")->assertOk()->json('run');
        $this->actingAs($op, 'platform')->postJson($base, ['simulation_run_id' => $sim['id'], 'rules' => ['notice_indemnity']])->assertOk();
        $row = MarketRuleSet::where('market_key', 'FR')->where('rule_key', 'notice_indemnity')->firstOrFail();

        $v = collect($this->actingAs($reviewer, 'platform')->getJson('/api/platform/markets/FR/rules')->assertOk()->json('rules'))
            ->flatMap(fn ($r) => $r['versions'])->firstWhere('id', $row->id);
        $this->assertTrue($v['imported']);
        $this->assertSame($op->id, $v['proposed_by'], 'the importer is shown as the author');
        $this->assertNotEmpty($v['value']['_legal']['articles'], 'the official articles are given to the reviewer');
        $this->assertArrayHasKey('exceptions', $v['value']['_legal']);
        $this->assertNotNull($v['effective_from']);

        $body = ['decision' => 'validated', 'note' => 'Checked against the official article.', 'source_checked' => true];
        $url = "/api/platform/markets/FR/rules/versions/{$row->id}/legal-review";
        $this->actingAs($op, 'platform')->postJson($url, $body)->assertForbidden();
        $this->assertSame(RuleReviewStatus::TO_REVIEW, $row->fresh()->effectiveReviewStatus(), 'the importer cannot validate its own import');
        $this->actingAs($reviewer, 'platform')->postJson($url, $body)->assertOk();
        $this->assertSame(RuleReviewStatus::VALIDATED, $row->fresh()->effectiveReviewStatus());
    }

    /** ADR-960 — with automatic application on, the imported versions that pass every proof apply by themselves after the import. */
    public function test_with_automatic_application_the_grounded_imported_versions_apply_by_themselves(): void
    {
        Storage::fake('local');
        $this->presenceCompany();
        config(['regulatory.auto_apply' => true]);
        $op = $this->operator(['manage_markets'], 'markets960');
        $base = '/api/platform/markets/FR/law-import';
        $sim = $this->actingAs($op, 'platform')->postJson("$base/simulate")->assertOk()->json('run');
        $run = $this->actingAs($op, 'platform')->postJson($base, ['simulation_run_id' => $sim['id'], 'rules' => ['work_days_week_max']])->assertOk()->json('run');
        $row = MarketRuleSet::where('market_key', 'FR')->where('rule_key', 'work_days_week_max')->where('source', 'official')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame([RuleReviewStatus::VALIDATED, 'automatic'], [$row->effectiveReviewStatus(), $row->review_origin]);
        $this->assertGreaterThanOrEqual(1, \App\Modules\Workforce\Conventions\ConventionSyncRun::query()->find($run["id"])->stats["auto_validation"]["validated"]);
    }
}
