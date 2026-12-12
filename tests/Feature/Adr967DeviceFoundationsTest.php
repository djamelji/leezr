<?php

namespace Tests\Feature;

use App\Core\Audit\AuditAction;
use App\Core\Audit\PlatformAuditLog;
use App\Core\Devices\Contracts\DeviceApplication;
use App\Core\Devices\DeviceActor;
use App\Core\Devices\DeviceApplicationRegistry;
use App\Core\Devices\DeviceCapabilities;
use App\Core\Devices\DeviceLifecycle;
use App\Core\Devices\DeviceOwnerScope;
use App\Core\Devices\DeviceRetention;
use App\Core\Devices\DeviceSecrets;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DevicePairing;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Devices\Models\DeviceToken;
use App\Core\Modules\ModuleRegistry;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use App\Platform\RBAC\PlatformPermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-967 (DM-1A) — Device Manager foundations : a device is a machine identity that is never a user, holds only
 * catalogued capabilities capped by its approver, moves through a closed lifecycle (revocation terminal and immediate),
 * keeps no secret in clear, and lives outside the tenant perimeter.
 */
class Adr967DeviceFoundationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        config(['devices.applications' => [Adr967FakeApplication::class]]);
        $this->app->forgetInstance(DeviceApplicationRegistry::class);
    }

    private function operator(array $perms): PlatformUser
    {
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Devices', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $r = PlatformRole::create(['key' => 'role_'.Str::lower(Str::random(6)), 'name' => 'Role '.Str::random(4)]);
        $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u->roles()->attach($r);

        return $u;
    }

    private function device(string $status = DeviceStatus::ACTIVE, array $caps = ['device.heartbeat']): Device
    {
        return Device::create(['name' => 'Écran accueil', 'kind' => 'web', 'status' => $status, 'application_key' => 'fake_screen', 'capabilities' => $caps]);
    }

    private function token(Device $d, string $type = DeviceToken::ACCESS): string
    {
        $plain = DeviceSecrets::token($type === DeviceToken::ACCESS ? DeviceSecrets::PREFIX_ACCESS : DeviceSecrets::PREFIX_REFRESH);
        DeviceToken::create(['device_id' => $d->id, 'type' => $type, 'token_hash' => DeviceSecrets::hash($plain),
            'prefix' => DeviceSecrets::displayPrefix($plain), 'family_id' => (string) Str::ulid(), 'expires_at' => now()->addMinutes(15)]);

        return $plain;
    }

    // ── Perimeter ───────────────────────────────────────────────────────────

    public function test_device_tables_carry_no_tenant_link(): void
    {
        $tenant = ['companies', 'users', 'memberships'];
        foreach (['platform_devices', 'platform_device_pairings', 'platform_device_tokens', 'platform_device_sessions'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertFalse(Schema::hasColumn($table, 'company_id'), "$table must not carry company_id (V1 platform devices)");
            foreach (Schema::getForeignKeys($table) as $fk) {
                $this->assertNotContains($fk['foreign_table'], $tenant, "$table → {$fk['foreign_table']}");
            }
        }
    }

    public function test_a_device_is_never_a_user(): void
    {
        $uses = class_uses_recursive(Device::class);
        $this->assertNotInstanceOf(\Illuminate\Contracts\Auth\Authenticatable::class, new Device);
        $this->assertArrayNotHasKey(\Laravel\Sanctum\HasApiTokens::class, $uses);
        $this->assertArrayNotHasKey(\App\Core\Traits\BelongsToCompany::class, $uses);
        $this->assertFalse(method_exists(Device::class, 'hasPermission'), 'no RBAC entry point on a machine identity');
    }

    public function test_a_device_token_opens_no_platform_nor_company_route(): void
    {
        $plain = $this->token($this->device());
        $this->withHeaders(['Authorization' => "Bearer $plain"])->getJson('/api/platform/me')->assertStatus(401);
        $this->withHeaders(['Authorization' => "Bearer $plain"])->getJson('/api/me')->assertStatus(401);
    }

    public function test_company_owner_scope_is_refused_until_its_own_lot(): void
    {
        DeviceOwnerScope::assertSupported('platform');
        $this->expectException(\DomainException::class);
        DeviceOwnerScope::assertSupported('company');
    }

    public function test_core_devices_depends_on_no_module_nor_user_guard_and_never_writes_the_company_log(): void
    {
        $core = collect(\Illuminate\Support\Facades\File::allFiles(app_path('Core/Devices')));
        foreach ($core as $file) {
            $src = $file->getContents();
            $this->assertStringNotContainsString('App\\Modules\\', $src, $file->getFilename());
            $this->assertStringNotContainsString('App\\Platform\\', $src, $file->getFilename());
            $this->assertStringNotContainsString('use Laravel\\Sanctum', $src, $file->getFilename());
            $this->assertDoesNotMatchRegularExpression("/auth\\(\\s*'(platform|web|sanctum)'/", $src, $file->getFilename());
        }
        foreach ([...$core, ...\Illuminate\Support\Facades\File::allFiles(app_path('Modules/Platform/Devices'))] as $file) {
            $this->assertStringNotContainsString('logCompany', $file->getContents(), $file->getFilename().' : V1 devices write the Platform log only');
        }
    }

    // ── Rights ──────────────────────────────────────────────────────────────

    public function test_module_declares_rights_and_manage_devices_is_explicit_grant_only(): void
    {
        $manifest = ModuleRegistry::forScope('admin')['platform.devices'] ?? null;
        $this->assertNotNull($manifest);
        $this->assertSame(['view_devices', 'manage_devices'], array_column($manifest->permissions, 'key'));
        $this->assertContains('manage_devices', PlatformPermissionCatalog::EXPLICIT_GRANT_ONLY);
        $this->assertNotNull(PlatformPermission::where('key', 'manage_devices')->first(), 'synced by the seeder');
        $admin = PlatformRole::where('key', 'admin')->first();
        $this->assertFalse($admin->permissions()->where('key', 'manage_devices')->exists(), 'never offered automatically to admin');
    }

    public function test_capabilities_come_from_the_catalog_and_are_capped_by_the_approver(): void
    {
        $caps = app(DeviceCapabilities::class);
        $app = app(DeviceApplicationRegistry::class)->get('fake_screen');
        $finance = $this->operator(['view_billing']);

        $granted = $caps->grant($app, ['screen.finance'], fn ($p) => $finance->hasPermission($p));
        $this->assertSame(['device.config.read', 'device.heartbeat', 'screen.finance'], $granted);

        try {
            $caps->grant($app, ['screen.health'], fn ($p) => $finance->hasPermission($p));
            $this->fail('an approver can not grant what they do not hold');
        } catch (\DomainException) {
        }
        try {
            $caps->grant($app, ['platform.superadmin'], fn () => true);
            $this->fail('a capability outside the catalog is refused, whoever approves');
        } catch (\DomainException) {
        }
    }

    public function test_capabilities_no_longer_covered_are_detected_when_the_approver_loses_a_right(): void
    {
        $caps = app(DeviceCapabilities::class);
        $op = $this->operator(['view_billing', 'view_system_health']);
        $device = $this->device(DeviceStatus::ACTIVE, ['device.heartbeat', 'screen.finance', 'screen.health', 'screen.removed']);

        $this->assertSame(['screen.removed'], $caps->uncovered($device, fn ($p) => $op->hasPermission($p)), 'withdrawn from the catalog');
        $op->roles()->first()->permissions()->detach(PlatformPermission::where('key', 'view_billing')->value('id'));
        $this->assertSame(['screen.finance', 'screen.removed'], $caps->uncovered($device, fn ($p) => $op->fresh()->hasPermission($p)));
        $this->assertSame(['screen.finance', 'screen.health', 'screen.removed'], $caps->uncovered($device, fn () => false), 'approver gone or disabled');
    }

    public function test_a_device_outside_the_active_state_holds_no_capability(): void
    {
        foreach ([DeviceStatus::PENDING, DeviceStatus::SUSPENDED, DeviceStatus::REVOKED] as $status) {
            $this->assertFalse($this->device($status)->hasCapability('device.heartbeat'), $status);
        }
        $this->assertTrue($this->device()->hasCapability('device.heartbeat'));
    }

    public function test_application_registry_is_closed(): void
    {
        config(['devices.applications' => [Adr967FakeApplication::class, Adr967FakeApplication::class]]);
        $this->expectException(\LogicException::class);
        (new DeviceApplicationRegistry)->all();
    }

    // ── Lifecycle ───────────────────────────────────────────────────────────

    public function test_transitions_are_closed_and_revocation_is_terminal(): void
    {
        $this->assertTrue(DeviceStatus::canTransition('pending', 'active'));
        $this->assertTrue(DeviceStatus::canTransition('suspended', 'active'));
        $this->assertFalse(DeviceStatus::canTransition('pending', 'suspended'));
        foreach (DeviceStatus::ALL as $to) {
            $this->assertFalse(DeviceStatus::canTransition('revoked', $to), "revoked → $to");
        }

        $device = $this->device(DeviceStatus::REVOKED);
        $this->expectException(\DomainException::class);
        app(DeviceLifecycle::class)->suspend($device, 'x', DeviceActor::system());
    }

    public function test_suspension_and_revocation_cut_every_live_credential_and_are_audited_with_an_explicit_actor(): void
    {
        $op = $this->operator(['manage_devices', 'view_devices']);
        $life = app(DeviceLifecycle::class);
        $device = $this->device();
        $this->token($device);
        $this->token($device, DeviceToken::REFRESH);
        DeviceSession::create(['device_id' => $device->id, 'started_at' => now()]);

        // no HTTP request, no authenticated user : the actor comes ONLY from the explicit context (ChatGPT review G)
        $life->suspend($device, 'Écran déplacé', DeviceActor::operator($op->id));
        $this->assertSame('suspended', $device->status);
        $this->assertSame(0, DeviceToken::where('device_id', $device->id)->whereNull('revoked_at')->count());
        $this->assertSame('suspended', DeviceSession::where('device_id', $device->id)->value('end_reason'));
        $this->assertFalse($device->fresh()->isUsable(), 'a suspended device comes back only through a re-pairing');

        $life->revoke($device, 'Appareil perdu', DeviceActor::operator($op->id));
        $fresh = $device->fresh();
        $this->assertSame('revoked', $fresh->status);
        $this->assertNotNull($fresh->revoked_at);
        $this->assertSame($op->id, $fresh->revoked_by);

        $logs = PlatformAuditLog::where('target_type', 'device')->where('target_id', $device->public_id)->orderBy('created_at')->get();
        $this->assertSame([AuditAction::DEVICE_SUSPENDED, AuditAction::DEVICE_REVOKED], $logs->pluck('action')->all());
        $this->assertSame(['admin'], $logs->pluck('actor_type')->unique()->values()->all());
        $this->assertSame([$op->id], $logs->pluck('actor_id')->unique()->values()->all());
        $this->assertSame('warning', $logs->last()->severity);
    }

    public function test_system_and_device_actors_are_never_attributed_to_a_logged_in_operator(): void
    {
        $op = $this->operator(['manage_devices']);
        $this->actingAs($op, 'platform');
        request()->setUserResolver(fn ($guard = null) => auth()->guard($guard)->user());   // even with an operator known to the request
        $device = $this->device();
        app(DeviceLifecycle::class)->suspend($device, 'Réutilisation de jeton détectée', DeviceActor::system());
        $other = $this->device();
        app(DeviceLifecycle::class)->revoke($other, 'Auto-révocation', DeviceActor::device($other->id));
        $rows = PlatformAuditLog::whereIn('target_id', [$device->public_id, $other->public_id])->orderBy('created_at')->get();
        $this->assertSame(['system', 'device'], $rows->pluck('actor_type')->all());
        $this->assertSame([null, $other->id], $rows->pluck('actor_id')->all());
    }

    // ── Secrets ─────────────────────────────────────────────────────────────

    public function test_secrets_are_never_stored_in_clear(): void
    {
        $device = $this->device();
        $plain = $this->token($device);
        $row = DeviceToken::where('device_id', $device->id)->first();
        $this->assertNotSame($plain, $row->token_hash);
        $this->assertSame(hash('sha256', $plain), $row->token_hash);
        $this->assertStringStartsWith('lzd_at_', $row->prefix);
        $this->assertSame(11, strlen($row->prefix), 'prefix + 4 characters only');
        $this->assertArrayNotHasKey('token_hash', $row->toArray());
        $this->assertSame(47, strlen($plain));
    }

    public function test_user_codes_follow_rfc_8628_and_are_hmac_hashed(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $code = DeviceSecrets::userCode();
            $this->assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{4}-[BCDFGHJKLMNPQRSTVWXZ]{4}$/', $code);
        }
        $this->assertSame('BCDFGHJK', DeviceSecrets::normaliseUserCode(' bcdf-ghjk '));
        $this->assertNull(DeviceSecrets::normaliseUserCode('BCDF-GHJA'), 'vowels are not in the alphabet');
        $this->assertNull(DeviceSecrets::normaliseUserCode('BCDF'));
        $h = DeviceSecrets::hashUserCode('BCDFGHJK');
        $this->assertSame(hash_hmac('sha256', 'BCDFGHJK', config('app.key')), $h);
        $this->assertNotSame(hash('sha256', 'BCDFGHJK'), $h, 'a plain hash of a short code could be enumerated');
    }

    // ── Retention ───────────────────────────────────────────────────────────

    public function test_retention_purges_technical_rows_and_keeps_devices(): void
    {
        $device = $this->device(DeviceStatus::REVOKED);
        DevicePairing::create(['device_code_hash' => Str::random(64), 'user_code_hash' => Str::random(64), 'expires_at' => now()->subDays(8)]);
        DevicePairing::create(['device_code_hash' => Str::random(64), 'user_code_hash' => Str::random(64), 'expires_at' => now()->addMinutes(5)]);
        $this->token($device);
        DeviceToken::query()->update(['revoked_at' => now()->subDays(31)]);
        $device->forceFill(['revoked_at' => now()->subDays(31)])->save();       // family closed : its device was revoked long ago
        DeviceSession::create(['device_id' => $device->id, 'started_at' => now()->subDays(200), 'ended_at' => now()->subDays(190)]);
        DeviceSession::create(['device_id' => $device->id, 'started_at' => now()->subDay()]);

        $this->assertSame(['pairings' => 1, 'tokens' => 1, 'sessions' => 1], app(DeviceRetention::class)->purge());
        $this->assertSame(1, DevicePairing::count());
        $this->assertSame(1, DeviceSession::count(), 'open sessions are never purged');
        $this->assertNotNull($device->fresh(), 'a revoked device stays as an audit anchor');
    }
}

/** A test-only client application : two capabilities bound to two different Platform permissions. */
class Adr967FakeApplication implements DeviceApplication
{
    public function key(): string
    {
        return 'fake_screen';
    }

    public function label(): string
    {
        return 'devices.apps.fake';
    }

    public function ownerScopes(): array
    {
        return ['platform'];
    }

    public function capabilities(): array
    {
        return [
            'screen.finance' => ['label' => 'Finance', 'permission' => 'view_billing'],
            'screen.health' => ['label' => 'Health', 'permission' => 'view_system_health'],
        ];
    }

    public function configRules(): array
    {
        return ['theme' => ['sometimes', 'in:light,dark']];
    }
}
