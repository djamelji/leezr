<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Modules\Core\DataExport\Contract\DataExtractResource;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;

/**
 * ADR-974.8 (P1c-5.9) — the P2 read contract of an extraction, version 1 : its exact shape, each observable state derived
 * from the canonical business state (never invented), nothing sensitive, recipient-scoped, paginated ; the platform reads
 * metadata and the audit trail, never the archive.
 */
class Adr9748DataExtractContractTest extends TestCase
{
    use DownloadsCompanyExports, RefreshDatabase;

    private const KEYS = ['contract_version', 'id', 'origin', 'state', 'selection', 'outcome', 'requested_at', 'generated_at', 'expires_at', 'requested_by', 'recipient',
        'generation', 'datasets', 'size_bytes', 'integrity', 'volumes', 'downloads', 'available', 'reason', 'access', 'actions', 'requires_step_up'];

    private Company $company;

    private User $owner;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        Storage::fake('local');
        Notification::fake();
        $this->company = Company::create(['name' => 'Contract 9748', 'slug' => 'contract-9748', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->lockPath = sys_get_temp_dir().'/leezr-test-lock-'.Str::random(10).'/generation.lock';
        config(['company_lifecycle.export.machine_lock' => $this->lockPath, 'queue.default' => 'database']);
        ExtractCapacity::$freeSpace = fn () => (float) PHP_INT_MAX;
    }

    protected function tearDown(): void
    {
        ExtractCapacity::$freeSpace = null;
        @unlink($this->lockPath);
        @rmdir(dirname($this->lockPath));
        parent::tearDown();
    }

    private function delivered(array $extra = []): CompanyDataExport
    {
        $e = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::PENDING,
            'disk' => 'local', 'dispatch_token' => Str::random(8)] + $extra);
        app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);

        return $e->fresh();
    }

    private function row(string $status, array $extra = []): CompanyDataExport
    {
        return CompanyDataExport::forceCreate(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => $status, 'disk' => 'local'] + $extra);
    }

    private function list(User $u, string $query = ''): array
    {
        return $this->browserOf($u, $this->company->id)->getJson('/api/company/data-extracts'.$query)->assertOk()->json();
    }

    private function role(): int
    {
        return \App\Company\RBAC\CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r'.Str::random(5), 'name' => 'Membre'])->id;
    }

    private function operator(array $perms): PlatformUser
    {
        $tag = Str::lower(Str::random(6));
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => $tag, 'email' => "op-$tag@platform.test", 'password' => 'P@ssw0rd!Strong']);
        $r = PlatformRole::create(['key' => "r_$tag", 'name' => "R $tag"]);
        $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u->roles()->attach($r);

        return $u;
    }

    public function test_the_shape_is_versioned_exact_and_never_carries_anything_sensitive(): void
    {
        $e = $this->delivered();
        $list = $this->list($this->owner);
        $this->assertSame(1, $list['contract_version']);
        $this->assertSame(['page' => 1, 'per_page' => 20, 'total' => 1, 'last_page' => 1], $list['meta']);
        $item = $list['data'][0];
        $this->assertSame(self::KEYS, array_keys($item));
        $this->assertSame(['attempt', 'max_attempts', 'last_reason'], array_keys($item['generation']));
        $this->assertSame(['count', 'last_at'], array_keys($item['downloads']));
        $this->assertSame(['state' => 'ready', 'outcome' => 'complete', 'integrity' => 'published', 'available' => true, 'reason' => null, 'actions' => ['download', 'revoke'], 'requires_step_up' => true],
            array_intersect_key($item, array_flip(['state', 'outcome', 'integrity', 'available', 'reason', 'actions', 'requires_step_up'])));
        $this->assertSame(['check' => 'summary', 'result' => 'to_confirm', 'reason' => null, 'decided_at_download' => true], $item['access'], 'a list never says allowed');
        $volume = CompanyDataExportVolume::where('company_data_export_id', $e->id)->sole();
        $this->assertSame([['volume' => 1, 'role' => 'data', 'size_bytes' => (int) $volume->size_bytes, 'sha256' => $volume->sha256, 'integrity' => 'published']], $item['volumes']);

        $json = json_encode($this->browserOf($this->owner, $this->company->id)->getJson("/api/company/data-extracts/{$e->id}")->assertOk()->json());
        foreach (['company-exports', $e->path, 'lease_owner', 'dispatch_token', $e->fresh()->dispatch_token ?? 'none-left', 'abandoned', '"disk"', 'manifest'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_each_observable_state_is_derived_from_the_business_state_and_never_invented(): void
    {
        $future = now()->addDay();
        $cases = [
            'awaiting_approval' => $this->row(CompanyDataExport::AWAITING_APPROVAL, ['origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL]),
            'queued' => $this->row(CompanyDataExport::PENDING),
            'waiting_lock' => $this->row(CompanyDataExport::PENDING, ['lock_deferred_at' => now()]),
            'recovery_scheduled' => $this->row(CompanyDataExport::PENDING, ['recoveries' => 1, 'last_error' => 'db_connection']),
            'generating' => $this->row(CompanyDataExport::RUNNING, ['attempt' => 1, 'lease_owner' => 'host:1:x', 'lease_expires_at' => $future]),
            'failed' => $this->row(CompanyDataExport::FAILED, ['error' => 'deadline', 'last_error' => 'deadline', 'finished_at' => now()]),
            'rejected' => $this->row(CompanyDataExport::REJECTED, ['origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL]),
            'revoked' => $this->row(CompanyDataExport::REVOKED, ['finished_at' => now()]),
            'expired' => $this->row(CompanyDataExport::READY, ['path' => 'x.zip', 'finished_at' => now()->subDays(8), 'expires_at' => now()->subDay(), 'manifest' => ['files' => []]]),
            'regeneration_required' => $this->row(CompanyDataExport::READY, ['path' => 'x.zip', 'finished_at' => now(), 'expires_at' => $future, 'manifest' => ['files' => [['path' => 'documents/a.pdf']]]]),
        ];
        $cases['ready'] = $this->delivered();
        $byId = collect($this->list($this->owner, '?per_page=50')['data'])->keyBy('id');
        foreach ($cases as $state => $e) {
            $item = $byId[$e->id];
            $this->assertSame($state, $item['state'], $state);
            $this->assertContains($item['state'], DataExtractResource::STATES);
            $this->assertSame($state === 'ready', $item['available'], $state);
            $this->assertSame($state === 'ready' ? ['download', 'revoke'] : [], $item['actions'], $state); // P2 : the owner may also withdraw an available archive
            $this->assertSame($state === 'ready' ? 'to_confirm' : 'refused', $item['access']['result'], $state);
        }
        // never an invented progress : the attempt only while in progress or after a recovery, the reason as a stable code
        $this->assertNull($byId[$cases['queued']->id]['generated_at']);
        $this->assertSame(['attempt' => 2, 'max_attempts' => 3, 'last_reason' => 'db_connection'], $byId[$cases['recovery_scheduled']->id]['generation']);
        $this->assertSame('generation_failed', $byId[$cases['failed']->id]['reason']);
        $this->assertSame('regeneration_required', $byId[$cases['regeneration_required']->id]['reason']);
        $this->assertSame('unverifiable', $byId[$cases['regeneration_required']->id]['integrity']);
        $this->assertArrayNotHasKey('finalizing', array_flip(DataExtractResource::STATES), 'publication is one transaction : nothing to observe');
    }

    public function test_waiting_lock_is_shown_only_with_the_proof_of_a_deferral_and_cleared_by_the_claim(): void
    {
        $e = $this->row(CompanyDataExport::PENDING, ['dispatch_token' => 'tok']);
        $this->assertSame('queued', DataExtractResource::state($e));
        $this->assertTrue(app(CompanyDataExportService::class)->deferDelivery($e->id, 'tok'));
        $e->refresh();
        $this->assertSame('waiting_lock', DataExtractResource::state($e));
        $this->assertNotNull(app(CompanyDataExportService::class)->claim($e, $e->dispatch_token));
        $this->assertNull($e->fresh()->lock_deferred_at);
        $this->assertSame('generating', DataExtractResource::state($e->fresh()));
    }

    public function test_a_list_says_its_check_is_a_summary_the_detail_rechecks_every_document(): void
    {
        $e = $this->delivered();
        $manifest = $e->manifest;
        $manifest['delivered_documents'] = [...($manifest['delivered_documents'] ?? []), 'member_documents#999999']; // delivered, gone since
        CompanyDataExport::whereKey($e->id)->update(['manifest' => json_encode($manifest)]);
        $item = $this->list($this->owner)['data'][0];
        $this->assertSame([true, 'summary', 'to_confirm', ['download', 'revoke']], [$item['available'], $item['access']['check'], $item['access']['result'], $item['actions']],
            'a list never re-checks each document (seconds per large archive) : it never says allowed');
        $detail = $this->browserOf($this->owner, $this->company->id)->getJson("/api/company/data-extracts/{$e->id}")->assertOk()->json('data');
        $this->assertSame([true, null, ['check' => 'full', 'result' => 'refused', 'reason' => 'exposure_withdrawn', 'decided_at_download' => true], ['revoke']],
            [$detail['available'], $detail['reason'], $detail['access'], $detail['actions']], 'physically there, refused to this person (who may still withdraw it)');
        $manifest['delivered_documents'] = array_slice($manifest['delivered_documents'], 0, -1);
        CompanyDataExport::whereKey($e->id)->update(['manifest' => json_encode($manifest)]);
        $this->assertSame('allowed', $this->browserOf($this->owner, $this->company->id)->getJson("/api/company/data-extracts/{$e->id}")->json('data.access.result'), 'only a full check says allowed');
    }

    public function test_an_archive_without_a_published_digest_is_never_said_available(): void
    {
        $e = $this->delivered();
        CompanyDataExportVolume::where('company_data_export_id', $e->id)->delete(); // published before ADR-974.4
        $item = $this->list($this->owner)['data'][0];
        $this->assertSame(['unverifiable', false, 'integrity_unverifiable', 'refused', [], false],
            [$item['integrity'], $item['available'], $item['reason'], $item['access']['result'], $item['actions'], $item['requires_step_up']]);
    }

    public function test_an_archive_found_damaged_is_said_so_and_no_longer_offered(): void
    {
        $e = $this->delivered();
        CompanyDataExportVolume::where('company_data_export_id', $e->id)->update(['integrity_failed_at' => now(), 'integrity_reason' => 'integrity_mismatch']);
        $item = $this->list($this->owner)['data'][0];
        $this->assertSame(['damaged', false, 'archive_damaged', []], [$item['integrity'], $item['available'], $item['reason'], $item['actions']]);
        $this->assertSame('damaged', $item['volumes'][0]['integrity']);
    }

    public function test_a_member_sees_only_the_exceptional_extractions_delivered_to_them_without_any_billing_right(): void
    {
        $member = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $member->id, 'role' => 'user', 'company_role_id' => $this->role()]);
        $theirs = $this->delivered(['recipient_user_id' => $member->id, 'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL]);
        $owners = $this->delivered();
        $other = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $other->id, 'role' => 'user', 'company_role_id' => $this->role()]);

        $this->assertSame([$theirs->id], array_column($this->list($member)['data'], 'id'));
        $this->assertSame(['download'], $this->list($member)['data'][0]['actions']);
        $this->browserOf($member, $this->company->id)->getJson("/api/company/data-extracts/{$owners->id}")->assertNotFound();
        $this->assertSame([], $this->list($other)['data']);
        $this->browserOf($other, $this->company->id)->getJson("/api/company/data-extracts/{$theirs->id}")->assertNotFound();
        $this->assertCount(2, $this->list($this->owner)['data']);
        // another company's extraction : never
        $elsewhere = Company::create(['name' => 'Ailleurs', 'slug' => 'ailleurs-c9748', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $elsewhere->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->browserOf($this->owner, $elsewhere->id)->getJson("/api/company/data-extracts/{$owners->id}")->assertNotFound();
    }

    public function test_the_list_is_paginated_newest_first(): void
    {
        $ids = collect(range(1, 5))->map(fn () => $this->row(CompanyDataExport::FAILED, ['finished_at' => now()])->id);
        $p1 = $this->list($this->owner, '?per_page=2');
        $p3 = $this->list($this->owner, '?per_page=2&page=3');
        $this->assertSame($ids->reverse()->take(2)->values()->all(), array_column($p1['data'], 'id'));
        $this->assertSame([$ids->first()], array_column($p3['data'], 'id'));
        $this->assertSame(['page' => 3, 'per_page' => 2, 'total' => 5, 'last_page' => 3], $p3['meta']);
        $this->browserOf($this->owner, $this->company->id)->getJson('/api/company/data-extracts?per_page=51')->assertUnprocessable();
        $this->getJson('/api/company/data-extracts?page=0')->assertUnprocessable();
    }

    public function test_the_platform_reads_metadata_and_the_audit_trail_never_the_archive(): void
    {
        $e = $this->delivered();
        $base = "/api/platform/companies/{$this->company->id}/data-extracts";
        $this->actingAs($this->operator([]), 'platform')->getJson($base)->assertForbidden();
        $op = $this->operator(['view_companies']);
        $item = $this->actingAs($op, 'platform')->getJson($base)->assertOk()->json('data.0');
        $this->assertSame(self::KEYS, array_keys($item));
        $this->assertSame([true, null, [], false], [$item['available'], $item['access'], $item['actions'], $item['requires_step_up']], 'physically available ; a platform operator never downloads');
        $detail = $this->actingAs($op, 'platform')->getJson("$base/{$e->id}")->assertOk()->json('data');
        $this->assertSame(['company_export.ready'], array_column($detail['history'], 'action'));
        $this->assertSame(['action', 'actor_type', 'severity', 'at', 'result', 'volume'], array_keys($detail['history'][0]));
        $this->actingAs($op, 'platform')->getJson("/api/platform/companies/999999/data-extracts/{$e->id}")->assertNotFound();
        $this->assertContains($this->actingAs($op, 'platform')->get("$base/{$e->id}/download")->status(), [404, 405]);
    }
}
