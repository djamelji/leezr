<?php

namespace Tests\Feature;

use App\Core\Audit\CompanyAuditLog;
use App\Core\Models\Company;
use App\Modules\Platform\Audit\PlatformCompanyAuditProjection;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M-C.1 (2026-12-14) — Platform reads a company's audit log through an explicit projection: the details of HR and
 * unlisted events never leave the company, rows already recorded are covered, the source log is untouched.
 */
class MC1PlatformCompanyAuditProjectionTest extends TestCase
{
    use RefreshDatabase;

    /** Values that must never reach Platform, whatever key or event carries them. */
    private const SECRETS = ['SECRET-MEDICAL-REASON', 'SECRET-SALARY-2950', 'SECRET-IBAN-FR76', '203.0.113.77', 'SECRET-AGENT/1.0'];

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function log(Company $c, string $action, array $attrs): CompanyAuditLog
    {
        return CompanyAuditLog::create(['company_id' => $c->id, 'actor_id' => 1, 'actor_type' => 'user', 'action' => $action,
            'severity' => 'info', 'ip_address' => '203.0.113.77', 'user_agent' => 'SECRET-AGENT/1.0', 'created_at' => now()] + $attrs);
    }

    public function test_platform_never_reads_hr_or_unlisted_details_of_a_company_log(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $c = Company::create(['name' => 'MC1 Co', 'slug' => 'mc1-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);

        $absence = $this->log($c, 'workforce.absence_declared', ['diff_after' => ['reason' => 'SECRET-MEDICAL-REASON', 'employee_id' => 9]]);
        $amend = $this->log($c, 'workforce.contract_amendment.created', ['diff_after' => ['fields' => ['salary' => 'SECRET-SALARY-2950']]]);
        $unknown = $this->log($c, 'some.future_event', ['metadata' => ['iban' => 'SECRET-IBAN-FR76']]);
        // a listed administrative event: only its listed keys come out, an extra key slipped in by a writer does not
        $suspend = $this->log($c, 'company.suspended', ['diff_after' => ['status' => 'suspended', 'suspension_reason' => 'manual', 'note' => 'SECRET-MEDICAL-REASON']]);
        $plain = $this->log($c, 'member.role_changed', []);

        $as = $this->actingAs($this->operator(['view_audit_logs'], 'auditor'), 'platform');
        $res = $as->getJson('/api/platform/audit/companies?per_page=100')->assertOk();
        $body = $res->getContent();
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $body, "Platform must never read « {$secret} » from a company log");
        }

        $rows = collect($res->json('data'))->keyBy('id');
        $this->assertCount(5, $rows, 'every row stays listed: who / what / when');
        foreach ([$absence, $amend, $unknown] as $hidden) {
            $row = $rows[$hidden->id];
            $this->assertTrue($row['details_withheld']);
            $this->assertNull($row['diff_before']);
            $this->assertNull($row['diff_after']);
            $this->assertNull($row['metadata']);
            $this->assertArrayNotHasKey('ip_address', $row);
            $this->assertArrayNotHasKey('user_agent', $row);
        }
        $this->assertSame(['status' => 'suspended', 'suspension_reason' => 'manual'], $rows[$suspend->id]['diff_after']);
        $this->assertFalse($rows[$suspend->id]['details_withheld']);
        $this->assertFalse($rows[$plain->id]['details_withheld'], 'nothing withheld when there was nothing to show');

        // filters keep working on the projected rows
        $filtered = $as->getJson('/api/platform/audit/companies?action=workforce.absence_declared')->assertOk()->json('data');
        $this->assertSame([$absence->id], array_column($filtered, 'id'));

        // the source log is never modified (the company keeps its full trail)
        $this->assertSame('SECRET-MEDICAL-REASON', $absence->fresh()->diff_after['reason']);
        $this->assertSame('203.0.113.77', $absence->fresh()->ip_address);
    }

    public function test_the_projection_is_the_only_platform_read_of_company_log_details(): void
    {
        // the controller never returns a raw CompanyAuditLog row
        $ctrl = file_get_contents(app_path('Modules/Platform/Audit/Http/PlatformAuditLogController.php'));
        $this->assertStringContainsString('PlatformCompanyAuditProjection::row', $ctrl);

        // the activity feed exposes only « has_diff », never the details (its query selects metadata for internal use)
        $feed = file_get_contents(app_path('Modules/Platform/Activity/Http/PlatformActivityController.php'));
        $this->assertStringNotContainsString("'metadata' =>", $feed);
        $this->assertStringNotContainsString("'diff_after' =>", $feed);

        // no HR event is ever listed as Platform-visible
        foreach (array_keys(PlatformCompanyAuditProjection::VISIBLE) as $event) {
            $this->assertDoesNotMatchRegularExpression('/^(workforce|member|employee|person|payroll|absence|leave|contract|dsn|timesheet|shift|schedule)/', $event, "{$event} must stay company-only");
        }

        // the company's own audit view stays the company's (untouched by the projection)
        $company = file_get_contents(app_path('Modules/Core/Audit/Http/CompanyAuditLogController.php'));
        $this->assertStringNotContainsString('PlatformCompanyAuditProjection', $company);
    }
}
