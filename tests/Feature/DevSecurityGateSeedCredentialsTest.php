<?php

namespace Tests\Feature;

use App\Core\Models\User;
use App\Core\System\SeedCredentials;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * DEV security gate (doc 43) — a synchronisation never replaces the credentials of an existing account, whatever
 * APP_ENV ; it never grants a role to an existing Platform account ; no public password is ever seeded ; the
 * development accounts are provisioned only explicitly, on an isolated environment, from a password file.
 */
class DevSecurityGateSeedCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private function sync(string $env): void
    {
        $this->app['env'] = $env;
        $this->artisan('system:sync', ['--force' => true])->assertSuccessful();
        $this->app['env'] = 'testing';
    }

    private function snapshot(): array
    {
        return [
            'users' => DB::table('platform_users')->orderBy('id')->get(['id', 'email', 'password', 'updated_at'])->map(fn ($r) => (array) $r)->all(),
            'role_user' => DB::table('platform_role_user')->orderBy('platform_user_id')->orderBy('platform_role_id')->get()->map(fn ($r) => (array) $r)->all(),
            'role_perm' => DB::table('platform_role_permission')->orderBy('platform_role_id')->orderBy('platform_permission_id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_sync_never_changes_existing_credentials_nor_grants_roles_in_any_environment(): void
    {
        $this->sync('testing'); // first install : admin@ created (random strong password, never public)
        $admin = PlatformUser::where('email', 'admin@leezr.com')->firstOrFail();
        $this->assertFalse(Hash::check('password', $admin->password), 'no public password at creation');
        $this->assertSame(0, PlatformUser::whereIn('email', ['dev@leezr.com', 'prod@leezr.com'])->count(), 'dev accounts are never seeded by a sync');

        // the owner sets a real password ; an operator without any role exists
        $admin->forceFill(['password' => 'Owner-Real-Passw0rd!'])->save();
        $nobody = PlatformUser::create(['email' => 'nobody@platform.test', 'first_name' => 'No', 'last_name' => 'Role', 'password' => 'Nobody-Passw0rd-123']);
        $super = PlatformRole::where('key', 'super_admin')->first();
        $admin->roles()->detach($super->id); // even the seeded owner : a sync does not give it back silently
        $before = $this->snapshot();

        foreach (['local', 'testing', 'production', 'local'] as $env) { // twice local : successive runs
            $this->sync($env);
            $this->assertEquals($before, $this->snapshot(), "sync in {$env} changed credentials, roles or role permissions");
        }
        $this->assertTrue(Hash::check('Owner-Real-Passw0rd!', $admin->fresh()->password));
        $this->assertTrue($nobody->fresh()->roles()->doesntExist());
    }

    public function test_a_shared_environment_never_seeds_a_public_password(): void
    {
        foreach (['password', 'short', 'Password'] as $weak) {
            DB::table('platform_users')->delete();
            putenv("LEEZR_PLATFORM_ADMIN_PASSWORD={$weak}");
            $this->sync('production');
            $this->assertFalse(Hash::check($weak, PlatformUser::where('email', 'admin@leezr.com')->value('password')), "{$weak} must be refused");
        }
        putenv('LEEZR_PLATFORM_ADMIN_PASSWORD');

        // a seeded demo account on a non-isolated environment : random, never the public value nor the seed file
        $this->app['env'] = 'staging';
        $this->assertFalse(SeedCredentials::isolated());
        $u = SeedCredentials::upsert(User::class, ['email' => 'demo@co.test'], ['first_name' => 'D', 'last_name' => 'Emo', 'password' => SeedCredentials::NEW]);
        $this->app['env'] = 'testing';
        $this->assertFalse(Hash::check('password', $u->password));
        // an existing account keeps its credentials through upsert (any env)
        $u->forceFill(['password' => 'Kept-Passw0rd-123'])->save();
        SeedCredentials::upsert(User::class, ['email' => 'demo@co.test'], ['first_name' => 'Renamed', 'password' => SeedCredentials::NEW, 'password_set_at' => now()]);
        $this->assertTrue(Hash::check('Kept-Passw0rd-123', $u->fresh()->password));
        $this->assertSame('Renamed', $u->fresh()->first_name);
    }

    public function test_development_accounts_are_provisioned_only_explicitly_on_an_isolated_environment(): void
    {
        $this->sync('testing');
        $file = tempnam(sys_get_temp_dir(), 'pw');
        file_put_contents($file, 'password');
        $this->artisan('platform:provision-dev-accounts', ['--password-file' => $file])->assertFailed(); // public value refused
        file_put_contents($file, 'Isolated-Dev-Passw0rd-42');

        $this->app['env'] = 'production';
        $this->artisan('platform:provision-dev-accounts', ['--password-file' => $file])->assertFailed(); // shared environment refused
        $this->app['env'] = 'staging';
        $this->artisan('platform:provision-dev-accounts', ['--password-file' => $file])->assertFailed();
        $this->app['env'] = 'testing';
        $this->assertSame(0, PlatformUser::whereIn('email', ['dev@leezr.com', 'prod@leezr.com'])->count());

        $this->artisan('platform:provision-dev-accounts', ['--password-file' => $file])->assertSuccessful();
        $dev = PlatformUser::where('email', 'dev@leezr.com')->firstOrFail();
        $this->assertTrue(Hash::check('Isolated-Dev-Passw0rd-42', $dev->password));
        // a second run keeps an existing account untouched
        $dev->forceFill(['password' => 'Changed-By-Owner-123'])->save();
        $this->artisan('platform:provision-dev-accounts', ['--password-file' => $file])->assertSuccessful();
        $this->assertTrue(Hash::check('Changed-By-Owner-123', $dev->fresh()->password));
        @unlink($file);
    }

    public function test_the_deployment_preflight_refuses_dangerous_targets_and_public_passwords(): void
    {
        $this->sync('testing');
        $this->artisan('deploy:preflight', ['--target' => 'dev'])->assertFailed();                 // APP_ENV=testing on a server
        $this->app['env'] = 'staging';
        config(['app.debug' => false]);
        $this->artisan('deploy:preflight')->assertFailed();                                          // undeclared target
        $this->artisan('deploy:preflight', ['--target' => 'prod'])->assertFailed();                  // prod needs APP_ENV=production
        $this->artisan('deploy:preflight', ['--target' => 'dev', '--expect-database' => 'other'])->assertFailed(); // wrong database
        $this->artisan('deploy:preflight', ['--target' => 'dev'])->assertSuccessful();               // clean : seeded admin is random

        config(['app.debug' => true]);
        $this->artisan('deploy:preflight', ['--target' => 'dev'])->assertFailed();                   // debug on
        config(['app.debug' => false, 'documents.scanner.driver' => 'simulated']);
        $this->artisan('deploy:preflight', ['--target' => 'dev'])->assertFailed();                   // simulated antivirus
        config(['documents.scanner.driver' => 'none']);
        putenv('LEEZR_SEED_TEST_ADMINS=1');
        $this->artisan('deploy:preflight', ['--target' => 'dev'])->assertFailed();                   // retired seeding flag
        putenv('LEEZR_SEED_TEST_ADMINS');

        // an account that still accepts a public password blocks the deployment (rotation first)
        PlatformUser::create(['email' => 'exposed@platform.test', 'first_name' => 'E', 'last_name' => 'X', 'password' => 'password']);
        $this->artisan('deploy:preflight', ['--target' => 'dev'])->expectsOutputToContain('exposed@platform.test')->assertFailed();
        $this->app['env'] = 'testing';
    }
}
