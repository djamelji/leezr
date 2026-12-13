<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Modules\Core\DataExport\ExtractSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;

/**
 * ADR-982 (P2-c, D1) — a personalised archive : the person chooses modules among those they may receive (active,
 * deactivated with their history — never only the active ones), the choice is kept with the request apart from what is
 * delivered, the archive holds the chosen modules only and its manifest says what was not asked. A choice only narrows :
 * nothing locked opens, nothing is activated or billed, a module refused to the person cannot be chosen.
 */
class Adr982DataExtractSelectionTest extends TestCase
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
        $this->company = Company::create(['name' => 'Sélection 982', 'slug' => 'selection-982', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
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

    private function choices(User $u): array
    {
        return collect($this->browserOf($u, $this->company->id)->getJson('/api/company/data-extracts/options')->assertOk()->json('data'))->keyBy('key')->all();
    }

    private function build(int $id): CompanyDataExport
    {
        $e = CompanyDataExport::findOrFail($id);
        app(CompanyDataExportService::class)->deliver($e->id, $e->dispatch_token);

        return $e->fresh();
    }

    public function test_the_choice_lists_every_module_with_its_state_and_what_this_person_would_receive(): void
    {
        $this->browserOf($this->member(['roles.manage']), $this->company->id)->getJson('/api/company/data-extracts/options')->assertForbidden();

        $owner = $this->choices($this->owner);
        $declared = collect(DataExtractRegistry::datasets())->map->module()->unique()->sort()->values()->all();
        $this->assertSame($declared, collect(array_keys($owner))->sort()->values()->all(), 'every module that declares data, active today or not');
        $this->assertSame(ExtractSelection::ACTIVE, $owner['core.members']['state']);
        $this->assertTrue($owner['core.members']['selectable']);

        // a module never activated : nothing to extract, not offered ; once deactivated after use : offered, its data kept
        $unused = collect($owner)->firstWhere('state', ExtractSelection::NEVER_USED);
        $this->assertNotNull($unused, 'the plan leaves at least one module unused');
        $this->assertFalse($unused['selectable']);
        CompanyModule::create(['company_id' => $this->company->id, 'module_key' => $unused['key'], 'is_enabled_for_company' => false]);
        $again = $this->choices($this->owner)[$unused['key']];
        $this->assertSame(ExtractSelection::INACTIVE, $again['state']);
        $this->assertSame($again['available'] > 0, $again['selectable'], 'deactivated with its history : chosen like an active one');
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($this->company, $unused['key']), 'listing it activates nothing');

        // a member : the same exposure policy as the build — what no permission of theirs opens is unavailable to them
        $m = $this->choices($this->member(['data_extract.request', 'roles.manage']));
        $this->assertTrue($m['core.roles']['selectable']);
        $this->assertSame(0, $m['core.members']['available'], 'owner-only data stay the owner\'s');
        $this->assertFalse($m['core.members']['selectable']);
        $this->assertSame(['key', 'state', 'available', 'total', 'selectable'], array_keys($m['core.roles']), 'module keys and counts only');
    }

    public function test_a_personalised_archive_holds_the_chosen_modules_only_and_says_what_was_not_asked(): void
    {
        $id = $this->downloader($this->owner, $this->company->id)->postJson('/api/company/data-extracts', ['modules' => ['core.roles', 'core.roles']])
            ->assertStatus(202)->assertJsonPath('data.selection', ['modules' => ['core.roles']])->json('data.id');
        $e = $this->build($id);

        $this->assertSame(['modules' => ['core.roles']], $e->selection, 'what was asked is kept with the request');
        $this->assertSame(CompanyDataExport::READY, $e->status, 'a narrower archive is complete, never « partial »');
        $files = collect($e->manifest['files'])->pluck('path')->all();
        $this->assertContains('organisation/roles.csv', $files);
        foreach (['members.csv', 'company.json', 'billing/invoices.csv', 'audit/company_audit_log.csv'] as $other) {
            $this->assertNotContains($other, $files, "$other was not chosen");
        }
        $notAsked = collect($e->manifest['exclusions'])->where('code', 'dataset_not_selected')->pluck('what')->implode(' ');
        $this->assertStringContainsString('core.members:members', $notAsked, 'the manifest says what was not asked');
        $this->assertStringNotContainsString('core.roles:', $notAsked);
        $this->assertSame(['modules' => ['core.roles']], $this->browserOf($this->owner, $this->company->id)->getJson("/api/company/data-extracts/$id")->json('data.selection'));

        // a complete archive : no selection, nothing « not asked » (unchanged behaviour)
        CompanyDataExport::query()->update(['created_at' => now()->subHour()]);
        $full = $this->build($this->downloader($this->owner, $this->company->id)->postJson('/api/company/data-extracts')->assertStatus(202)->assertJsonPath('data.selection', null)->json('data.id'));
        $this->assertNull($full->selection);
        $this->assertSame([], collect($full->manifest['exclusions'])->where('code', 'dataset_not_selected')->all());
        $this->assertContains('members.csv', collect($full->manifest['files'])->pluck('path')->all());
    }

    public function test_a_choice_never_widens_and_is_refused_rather_than_silently_dropped(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class); // the request rate is not what is tested
        $member = $this->member(['data_extract.request', 'roles.manage']);
        $post = fn (User $u, array $body) => $this->downloader($u, $this->company->id)->postJson('/api/company/data-extracts', $body);

        $post($member, ['modules' => ['core.members']])->assertUnprocessable()->assertJsonValidationErrors('modules'); // owner-only for them
        $post($member, ['modules' => ['core.roles', 'core.members']])->assertUnprocessable(); // one refused : the whole choice is refused
        $post($member, ['modules' => []])->assertUnprocessable();
        $post($member, ['modules' => ['no.such_module']])->assertUnprocessable();
        $post($member, ['modules' => 'core.roles'])->assertUnprocessable();
        $unused = collect($this->choices($this->owner))->firstWhere('state', ExtractSelection::NEVER_USED);
        $post($this->owner, ['modules' => [$unused['key']]])->assertUnprocessable(); // never used : nothing to extract
        $this->assertSame(0, CompanyDataExport::count());

        // a member's personalised archive : the chosen module, within their own permissions
        $e = $this->build($post($member, ['modules' => ['core.roles']])->assertStatus(202)->json('data.id'));
        $this->assertSame(CompanyDataExport::ORIGIN_MEMBER, $e->origin);
        $this->assertContains('organisation/roles.csv', collect($e->manifest['files'])->pluck('path')->all());
    }
}
