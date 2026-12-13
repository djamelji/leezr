<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;

/**
 * ADR-982 (P2-a) — Data Extract for members : `data_extract.request` lets a member request an extraction for themselves,
 * holding ONLY what their own business permissions open (a dataset no permission opens is the owner's : owner_only) ;
 * `data_extract.supervise` sees every extraction and withdraws an available archive, never downloads another's. Neither is
 * a billing right. The owner and the exceptional recipient are unchanged.
 */
class Adr982DataExtractMemberRequestTest extends TestCase
{
    use DownloadsCompanyExports, RefreshDatabase;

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
        CompanyPermissionCatalog::sync();
        Storage::fake('local');
        Notification::fake();
        $this->company = Company::create(['name' => 'Données 982', 'slug' => 'donnees-982', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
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

    private function member(array $permissions): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r'.Str::lower(Str::random(6)), 'name' => 'Rôle', 'is_administrative' => true]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permissions)->pluck('id'));
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    /** requested through the P2 endpoint (recent strong authentication), then built by the real path */
    private function requestAndBuild(User $u): CompanyDataExport
    {
        $id = $this->downloader($u, $this->company->id)->postJson('/api/company/data-extracts')->assertStatus(202)->json('data.id');
        $e = CompanyDataExport::findOrFail($id);
        app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);

        return tap($e->fresh(), fn ($e) => $this->assertContains($e->status, CompanyDataExport::AVAILABLE, (string) $e->error));
    }

    /** @return list<string> the dataset exclusion codes of the archive, by dataset key */
    private function withheld(CompanyDataExport $e, string $code): array
    {
        return collect($e->manifest['exclusions'] ?? [])->where('code', "dataset_$code")->pluck('item')->all();
    }

    private function list(User $u): array
    {
        return $this->browserOf($u, $this->company->id)->getJson('/api/company/data-extracts')->assertOk()->json('data');
    }

    public function test_requesting_needs_the_right_and_a_recent_strong_authentication_never_a_billing_right(): void
    {
        $plain = $this->member(['roles.view']);
        $this->downloader($plain, $this->company->id)->postJson('/api/company/data-extracts')->assertForbidden();
        $this->assertSame([], $this->list($plain), 'a member without the right sees no extraction');

        $requester = $this->member(['data_extract.request']);
        $this->browserOf($requester, $this->company->id)->postJson('/api/company/data-extracts')->assertForbidden()->assertJsonPath('reason', 'step_up_required');
        $this->assertSame(0, CompanyDataExport::count());

        $this->downloader($requester, $this->company->id)->postJson('/api/company/data-extracts')->assertStatus(202)
            ->assertJsonPath('data.origin', CompanyDataExport::ORIGIN_MEMBER)->assertJsonPath('data.contract_version', 1);
        $this->assertFalse($requester->hasCompanyPermission($this->company, 'billing.manage'));
        $this->assertSame(CompanyDataExport::ORIGIN_OWNER, (function () {
            $this->downloader($this->owner, $this->company->id);
            CompanyDataExport::query()->update(['created_at' => now()->subHour(), 'status' => CompanyDataExport::FAILED]); // cooldown, one at a time

            return $this->postJson('/api/company/data-extracts')->assertStatus(202)->json('data.origin');
        })());
    }

    public function test_a_members_extraction_holds_only_what_their_own_permissions_open(): void
    {
        $requester = $this->member(['data_extract.request', 'roles.manage']);
        $e = $this->requestAndBuild($requester);
        $files = collect($e->manifest['files'])->pluck('path')->all();

        $this->assertContains('organisation/roles.csv', $files, 'a dataset their permission opens is delivered');
        foreach (['members.csv', 'billing/invoices.csv', 'audit/company_audit_log.csv', 'company.json'] as $ownerOnly) {
            $this->assertNotContains($ownerOnly, $files, "$ownerOnly : no permission opens it, the right to request grants nothing");
        }
        $this->assertNotEmpty($this->withheld($e, 'owner_only'), 'declared as withheld, never silently missing');
        $this->assertSame([], array_filter($files, fn ($p) => str_starts_with($p, 'documents/') && $p !== 'documents/index.csv'), 'no document a permission does not open');

        // the owner's own extraction is unchanged : everything the export right alone gives
        CompanyDataExport::query()->update(['created_at' => now()->subHour()]);
        $mine = collect($this->requestAndBuild($this->owner)->manifest['files'])->pluck('path')->all();
        $this->assertContains('members.csv', $mine);
        $this->assertContains('billing/invoices.csv', $mine);
    }

    public function test_only_the_requester_downloads_a_supervisor_sees_and_withdraws_never_downloads(): void
    {
        $requester = $this->member(['data_extract.request', 'roles.manage']);
        $other = $this->member(['data_extract.request']);
        $supervisor = $this->member(['data_extract.supervise']);
        $e = $this->requestAndBuild($requester);

        $this->downloader($requester, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertCreated();
        $this->assertSame(['download'], $this->list($requester)[0]['actions'], 'their own archive ; no withdrawal right');

        $this->assertSame([], $this->list($other), 'another requester never sees it');
        $this->downloader($other, $this->company->id)->getJson("/api/company/data-extracts/{$e->id}")->assertNotFound();
        $this->downloader($other, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'owner_only');

        $seen = $this->list($supervisor);
        $this->assertSame([$e->id], array_column($seen, 'id'), 'the supervisor sees every extraction');
        $this->assertSame(['revoke'], $seen[0]['actions'], 'supervising is never a download right');
        // never what the archive holds, indirectly : which categories are missing (discipline, pay…) and how many
        $this->downloader($requester, $this->company->id);
        CompanyDataExport::whereKey($e->id)->update(['manifest' => json_encode(['missing' => [['part' => 'workforce/discipline', 'reason' => 'failed', 'count' => 3]]] + $e->manifest)]);
        $this->assertSame([[], true], [$this->list($supervisor)[0]['datasets']['missing'], $this->list($supervisor)[0]['datasets']['restricted']]);
        $detail = $this->browserOf($supervisor, $this->company->id)->getJson("/api/company/data-extracts/{$e->id}")->assertOk()->json('data.datasets');
        $this->assertSame([[], true], [$detail['missing'], $detail['restricted']]);
        $this->assertSame([false, 'workforce/discipline'], [$this->list($requester)[0]['datasets']['restricted'], $this->list($requester)[0]['datasets']['missing'][0]['part']], 'its recipient is told');
        $this->downloader($supervisor, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'owner_only');

        $this->browserOf($other, $this->company->id)->postJson("/api/company/data-extracts/{$e->id}/revoke")->assertForbidden();
        $this->browserOf($supervisor, $this->company->id)->postJson("/api/company/data-extracts/{$e->id}/revoke")->assertOk()->assertJsonPath('data.state', 'revoked');
        $this->assertSame(CompanyDataExport::REVOKED, $e->fresh()->status);
        $this->browserOf($supervisor, $this->company->id)->postJson("/api/company/data-extracts/{$e->id}/revoke")->assertStatus(409);
        $this->downloader($requester, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertStatus(410);
    }

    public function test_losing_the_right_to_request_or_a_permission_withdraws_the_members_archive(): void
    {
        $requester = $this->member(['data_extract.request', 'roles.manage']);
        $e = $this->requestAndBuild($requester);
        $role = CompanyRole::find($requester->membershipFor($this->company)->company_role_id);

        $role->permissions()->detach(CompanyPermission::where('key', 'roles.manage')->value('id'));
        $this->downloader($requester, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'exposure_withdrawn');

        $role->permissions()->sync(CompanyPermission::where('key', 'roles.manage')->pluck('id'));
        $this->downloader($requester, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'owner_only');
        $this->assertSame([], $this->list($requester), 'without the right, their past requests are no longer listed to them');
    }

    /**
     * ADR-982 (O1) — RÉSERVE R1 lifted : the datasets that had no business permission are now guarded by the application's
     * own one, so a designated recipient receives them only if they hold it (before : on the two operators' approval alone).
     * Never « owner only » for them : what no permission opens (time) still reaches them, as before.
     */
    public function test_the_exceptional_recipient_receives_what_their_permissions_open(): void
    {
        $deliver = function (User $recipient): CompanyDataExport {
            $e = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => null, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
                'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL, 'recipient_user_id' => $recipient->id, 'dispatch_token' => Str::random(8)]);
            app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);

            return $e->fresh();
        };
        $plain = $this->member([]);
        $e = $deliver($plain);
        $files = collect($e->manifest['files'])->pluck('path')->all();
        foreach (['members.csv', 'company.json', 'billing/invoices.csv', 'audit/company_audit_log.csv'] as $guarded) {
            $this->assertNotContains($guarded, $files, "$guarded : its permission is now required");
        }
        $this->assertNotEmpty($this->withheld($e, 'permission_denied'), 'declared, never silent');
        $this->assertSame([], $this->withheld($e, 'owner_only'), 'owner_only is a member request\'s rule only');
        $this->assertSame([$e->id], array_column($this->list($plain), 'id'));

        $holder = $this->member(['members.view', 'members.manage', 'settings.view', 'billing.manage', 'audit.view']);
        $files = collect($deliver($holder)->manifest['files'])->pluck('path')->all();
        foreach (['members.csv', 'company.json', 'billing/invoices.csv', 'audit/company_audit_log.csv'] as $opened) {
            $this->assertContains($opened, $files, "$opened : the application's permission opens it");
        }
    }

    public function test_a_suspended_company_recovers_its_data_through_its_owner_or_recipient_only(): void
    {
        $recipient = $this->member([]);
        $e = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => null, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
            'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL, 'recipient_user_id' => $recipient->id, 'dispatch_token' => Str::random(8)]);
        app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);
        $requester = $this->member(['data_extract.request']);
        $supervisor = $this->member(['data_extract.supervise']);
        CompanyDataExport::query()->update(['created_at' => now()->subHour()]); // the cooldown is not what is tested
        DB::table('companies')->where('id', $this->company->id)->update(['status' => 'suspended']);

        // reading what one may see stays open : the recipient reaches their archive (and its detail), the server filters
        $this->assertSame([$e->id], array_column($this->list($recipient), 'id'));
        $this->browserOf($recipient, $this->company->id)->getJson("/api/company/data-extracts/{$e->id}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->assertSame([], $this->list($requester));
        // a member's own request is an ordinary feature : closed while suspended, even strongly authenticated
        $this->downloader($requester, $this->company->id)->postJson('/api/company/data-extracts')->assertForbidden()
            ->assertJsonPath('message', __('companyExport.suspended_owner_only'));
        $this->assertSame(1, CompanyDataExport::count());
        // withdrawing is not recovery : closed while suspended, for the supervisor and the owner alike
        $this->downloader($supervisor, $this->company->id)->postJson("/api/company/data-extracts/{$e->id}/revoke")->assertForbidden()->assertJsonPath('code', 'company_suspended');
        $this->downloader($this->owner, $this->company->id)->postJson("/api/company/data-extracts/{$e->id}/revoke")->assertForbidden()->assertJsonPath('code', 'company_suspended');
        // the owner requests (ADR-846 : recovery by the owner) ; nothing else reopens
        $this->downloader($this->owner, $this->company->id)->postJson('/api/company/data-extracts')->assertStatus(202)->assertJsonPath('data.origin', CompanyDataExport::ORIGIN_OWNER);
        $this->assertSame(403, $this->browserOf($this->owner, $this->company->id)->getJson('/api/company/members')->status());
        $this->assertSame('suspended', DB::table('companies')->where('id', $this->company->id)->value('status'));
    }

    private function navKeys(User $u): array
    {
        return collect($this->browserOf($u, $this->company->id)->getJson('/api/nav')->assertOk()->json('groups'))->flatMap(fn ($g) => collect($g['items'] ?? [])->flatMap(
            fn ($i) => array_merge([$i['key'] ?? null], array_column($i['children'] ?? [], 'key'))))->filter()->values()->all();
    }

    /** ADR-982 (D4) — the menu entry follows what the person has there ; a convenience only, the endpoints decide */
    public function test_the_menu_offers_company_data_to_whoever_has_something_there_and_only_while_it_lasts(): void
    {
        $this->assertContains('company-data', $this->navKeys($this->owner));
        $this->assertContains('company-data', $this->navKeys($this->member(['data_extract.request'])));
        $this->assertContains('company-data', $this->navKeys($this->member(['data_extract.supervise'])));
        $plain = $this->member(['roles.view']);
        $this->assertNotContains('company-data', $this->navKeys($plain));

        // a designated recipient : while an archive delivered to them can be downloaded
        $e = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => null, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
            'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL, 'recipient_user_id' => $plain->id, 'dispatch_token' => Str::random(8)]);
        app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);
        $this->assertContains('company-data', $this->navKeys($plain), 'an available archive delivered to them');
        $this->assertNotContains('my-space', array_diff($this->navKeys($plain), $this->navKeys($this->member(['roles.view']))), 'not part of « Mon espace »');

        $e->fresh()->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertNotContains('company-data', $this->navKeys($plain), 'gone once its last archive expired');
        $e->fresh()->forceFill(['expires_at' => now()->addDay()])->save();
        app(CompanyDataExportService::class)->revoke($e->fresh());
        $this->assertNotContains('company-data', $this->navKeys($plain), 'gone once it is withdrawn');
        // the page itself stays reachable : the server shows them their past deliveries, never a download
        $this->assertSame([[$e->id, []]], array_map(fn ($i) => [$i['id'], $i['actions']], $this->list($plain)));
    }

    /**
     * ADR-982 (O1, ChatGPT reserve) — an exceptional archive built before those datasets were guarded never recorded them :
     * for a recipient lacking one of their permissions its conformity cannot be shown — refused (regeneration), never
     * modified ; it stays downloadable for a recipient who holds them, and a new archive records its rights.
     */
    public function test_an_exceptional_archive_from_before_the_mapping_does_not_bypass_it(): void
    {
        $admit = fn (CompanyDataExport $e, User $u) => \App\Modules\Core\DataExport\Download\DownloadAdmission::check($this->company, $u, $e->fresh(), null, null, audit: false, stepUp: false, documents: false);
        $deliver = function (User $recipient): CompanyDataExport {
            $e = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => null, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
                'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL, 'recipient_user_id' => $recipient->id, 'dispatch_token' => Str::random(8)]);
            app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);

            return $e->fresh();
        };
        $plain = $this->member([]);
        $new = $deliver($plain);
        $this->assertSame(\App\Modules\Core\DataExport\CompanyDataExportBuilder::DATASET_RIGHTS, $new->manifest['dataset_rights']);
        $this->assertArrayHasKey('volume', $admit($new, $plain), 'built under the mapping : its content already follows it');

        // the same archive as built before the mapping (no rights version) : the recipient lacks the permissions now required
        $legacy = $new->manifest;
        unset($legacy['dataset_rights']);
        $new->forceFill(['manifest' => $legacy])->save();
        $this->assertSame('regeneration_required', $admit($new, $plain)['reason'] ?? null);
        $this->assertSame($legacy, $new->fresh()->manifest, 'never modified');

        $holder = $this->member(['members.view', 'members.manage', 'settings.view', 'billing.manage', 'audit.view', 'jobdomain.view', 'shipments.view', 'workforce.view', 'workforce.view_all', 'workforce.contracts']);
        $old = $deliver($holder);
        $m = $old->manifest;
        unset($m['dataset_rights']);
        $old->forceFill(['manifest' => $m])->save();
        $this->assertArrayHasKey('volume', $admit($old, $holder), 'a recipient holding every permission : nothing to bypass');
    }

    /** ADR-982 (D2) — an archive is delivered to one person : the owner supervises the others', never downloads them */
    public function test_the_owner_never_downloads_an_archive_delivered_to_someone_else(): void
    {
        $admit = fn (CompanyDataExport $e, User $u) => \App\Modules\Core\DataExport\Download\DownloadAdmission::check($this->company, $u, $e->fresh(), null, null, audit: false, stepUp: false, documents: false);
        $exceptional = function (User $recipient): CompanyDataExport {
            $e = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => null, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
                'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL, 'recipient_user_id' => $recipient->id, 'dispatch_token' => Str::random(8)]);
            app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);

            return $e->fresh();
        };
        $requester = $this->member(['data_extract.request', 'roles.manage']);
        $mine = $this->requestAndBuild($requester);
        $this->assertArrayHasKey('volume', $admit($mine, $requester));
        $this->assertSame('owner_only', $admit($mine, $this->owner)['reason'] ?? null, 'a member\'s own request');
        $row = collect($this->list($this->owner))->firstWhere('id', $mine->id);
        $this->assertNotContains('download', $row['actions'], 'supervising is not receiving');
        $this->assertContains('revoke', $row['actions']);
        $other = $exceptional($this->member([]));
        $this->assertSame('owner_only', $admit($other, $this->owner)['reason'] ?? null, 'designated to someone else');
        $this->assertArrayHasKey('volume', $admit($exceptional($this->owner), $this->owner), 'designated to the owner : theirs');
    }
}
