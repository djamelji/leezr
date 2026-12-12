<?php

namespace Tests\Feature;

use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\Models\User;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * ADR-966.20 — RFC 6238 §5.2 : a TOTP code already accepted is never accepted again, whatever the path (activation, login,
 * step-up for a signature, sensitive operation) and whatever the adjacent step of the window it belongs to. The step is
 * consumed under a row lock in the same transaction ; only the step is stored, never the code. Backup codes keep their
 * own single use. Concurrency on MySQL : scripts/race (DEV recipe, see ADR).
 */
class Adr96620TotpReplayTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $g2fa;

    private TwoFactorService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->g2fa = new Google2FA;
        $this->service = app(TwoFactorService::class);
    }

    private function step(int $offset = 0): int
    {
        return intdiv(time(), 30) + $offset;
    }

    private function code(string $secret, int $step): string
    {
        return $this->g2fa->oathTotp($secret, $step);
    }

    /** an enabled factor, confirmed two steps ago */
    private function enabled(User|PlatformUser $user): string
    {
        $secret = $this->service->enable($user)['secret'];
        $this->assertTrue($this->service->confirm($user, $this->code($secret, $this->step())));
        TwoFactorCredential::where('authenticatable_id', $user->id)->where('authenticatable_type', get_class($user))->update(['last_totp_timestep' => $this->step(-2)]);

        return $secret;
    }

    public function test_the_activation_code_cannot_open_a_session(): void
    {
        $user = User::factory()->create();
        $secret = $this->service->enable($user)['secret'];
        $code = $this->code($secret, $this->step());
        $this->assertTrue($this->service->confirm($user, $code));
        $this->assertFalse($this->service->verify($user, $code), 'the code that activated the factor is spent');
    }

    public function test_a_login_code_is_accepted_once_and_never_again(): void
    {
        $user = User::factory()->create();
        $secret = $this->enabled($user);
        $code = $this->code($secret, $this->step());
        $this->assertTrue($this->service->verify($user, $code));
        $this->assertFalse($this->service->verify($user, $code), 'replay at login');
        $this->assertNull($this->service->disableWithCode($user, $code), 'replay for a sensitive operation');
        $this->assertNotNull(TwoFactorCredential::where('authenticatable_id', $user->id)->first(), 'nothing changed');
    }

    public function test_adjacent_steps_of_the_window_cannot_go_back(): void
    {
        $user = User::factory()->create();
        $secret = $this->enabled($user);
        $this->assertTrue($this->service->verify($user, $this->code($secret, $this->step(1))), 'the next step is in the window');
        $this->assertFalse($this->service->verify($user, $this->code($secret, $this->step())), 'an earlier step after a later one');
        $this->assertFalse($this->service->verify($user, $this->code($secret, $this->step(-1))), 'the previous step');
        $this->assertFalse($this->service->verify($user, $this->code($secret, $this->step(1))), 'the same step again');
    }

    public function test_a_sensitive_operation_code_cannot_be_used_to_log_in(): void
    {
        $user = User::factory()->create();
        $secret = $this->enabled($user);
        $code = $this->code($secret, $this->step());
        $this->assertSame('totp', $this->service->regenerateBackupCodesWithCode($user, $code)['factor']);
        $this->assertFalse($this->service->verify($user, $code));
        $this->assertNull($this->service->regenerateBackupCodesWithCode($user, $code));
    }

    public function test_steps_are_isolated_per_identity_and_factor(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $platform = PlatformUser::create(['first_name' => 'P', 'last_name' => 'Admin', 'email' => 'p-totp@leezr.test', 'password' => bcrypt('x')]);
        $sa = $this->enabled($a);
        $sb = $this->enabled($b);
        $sp = $this->enabled($platform);
        $this->assertTrue($this->service->verify($a, $this->code($sa, $this->step(1))));
        $this->assertTrue($this->service->verify($b, $this->code($sb, $this->step())), 'another user keeps their own step');
        $this->assertTrue($this->service->verify($platform, $this->code($sp, $this->step())), 'another identity type keeps its own step');
    }

    public function test_backup_codes_stay_single_use_and_separate(): void
    {
        $user = User::factory()->create();
        $secret = $this->enabled($user);
        $backup = TwoFactorCredential::where('authenticatable_id', $user->id)->first()->backup_codes[0];
        $this->assertTrue($this->service->verify($user, $this->code($secret, $this->step())));
        $this->assertTrue($this->service->verify($user, $backup), 'a backup code is not a TOTP step');
        $this->assertFalse($this->service->verify($user, $backup), 'consumed');
    }

    public function test_only_the_step_is_stored_never_the_code(): void
    {
        $user = User::factory()->create();
        $secret = $this->enabled($user);
        $code = $this->code($secret, $this->step());
        $this->assertTrue($this->service->verify($user, $code));
        $row = (array) DB::table('two_factor_credentials')->where('authenticatable_id', $user->id)->first();
        $this->assertSame($this->step(), (int) $row['last_totp_timestep']);
        $this->assertStringNotContainsString($code, json_encode(array_diff_key($row, ['last_totp_timestep' => 1, 'secret' => 1, 'backup_codes' => 1])));
    }

    public function test_http_login_replay_is_refused(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password')]);
        $secret = $this->enabled($user);
        $code = $this->code($secret, $this->step());
        $login = fn () => $this->withHeader('Origin', 'https://leezr.test')->postJson('/api/login', ['email' => $user->email, 'password' => 'password']);
        $login();
        $this->withHeader('Origin', 'https://leezr.test')->postJson('/api/2fa/verify', ['code' => $code])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $login();
        $this->withHeader('Origin', 'https://leezr.test')->postJson('/api/2fa/verify', ['code' => $code])->assertStatus(422);
    }
}
