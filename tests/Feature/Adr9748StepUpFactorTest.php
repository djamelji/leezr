<?php

namespace Tests\Feature;

use App\Core\Auth\RecentStepUp;
use App\Core\Auth\TwoFactorCredential;
use App\Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-974.8 (P1c-5.9) — RecentStepUp names its factor. A `password` proof exists only for an account without an active
 * second factor, is consulted only by a caller that accepts it, and dies with a new second factor or a new password.
 * The platform's callers (default) keep accepting a fresh code only.
 */
class Adr9748StepUpFactorTest extends TestCase
{
    use RefreshDatabase;

    private function freshSession()
    {
        $session = $this->app['session']->driver();
        $session->setId(Str::random(40));

        return $session;
    }

    private function enable2fa(User $u): TwoFactorCredential
    {
        return TwoFactorCredential::create(['authenticatable_type' => User::class, 'authenticatable_id' => $u->id, 'secret' => 'JBSWY3DPEHPK3PXP',
            'backup_codes' => [], 'confirmed_at' => now(), 'enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_password_proof_is_accepted_only_by_a_caller_that_accepts_it(): void
    {
        $u = User::factory()->create();
        $s = $this->freshSession();
        RecentStepUp::recordPassword($s, $u, 'web');
        $this->assertSame('password', $s->get('auth.recent_step_up')['factor']);
        $this->assertFalse(RecentStepUp::holds($s, $u, 'web'), 'a default (second-factor) caller refuses it');
        $this->assertNull(RecentStepUp::validUntil($s, $u, 'web'));
        $this->assertTrue(RecentStepUp::holds($s, $u, 'web', [RecentStepUp::TOTP, RecentStepUp::PASSWORD]));
        $this->assertFalse(RecentStepUp::holds($s, $u, 'platform', [RecentStepUp::PASSWORD]), 'bound to its guard');
        $this->assertFalse(RecentStepUp::holds($s, User::factory()->create(), 'web', [RecentStepUp::PASSWORD]), 'and to its user');
        $s->migrate(true);
        $this->assertFalse(RecentStepUp::holds($s, $u, 'web', [RecentStepUp::PASSWORD]), 'and to its session');
    }

    public function test_a_password_proof_is_refused_when_a_second_factor_is_active(): void
    {
        $u = User::factory()->create();
        $this->enable2fa($u);
        $s = $this->freshSession();
        try {
            RecentStepUp::recordPassword($s, $u, 'web');
            $this->fail('a password proof for an account with an active second factor');
        } catch (\LogicException) {
        }
        $this->assertNull($s->get('auth.recent_step_up'), 'nothing recorded');
    }

    public function test_a_password_proof_dies_when_a_second_factor_is_enabled_or_the_password_changes(): void
    {
        $u = User::factory()->create();
        $s = $this->freshSession();
        $accept = [RecentStepUp::PASSWORD];
        RecentStepUp::recordPassword($s, $u, 'web');
        $this->assertTrue(RecentStepUp::holds($s, $u, 'web', $accept));
        $c = $this->enable2fa($u);
        $this->assertFalse(RecentStepUp::holds($s, $u->fresh(), 'web', $accept), 'a second factor enabled afterwards');
        $c->delete();
        $this->assertTrue(RecentStepUp::holds($s, $u->fresh(), 'web', $accept), 'the same password, no second factor : the proof stands');

        $u->forceFill(['password' => Hash::make('another-password')])->save();
        $this->assertFalse(RecentStepUp::holds($s, $u->fresh(), 'web', $accept), 'the password changed');
    }

    public function test_a_second_factor_proof_satisfies_a_caller_that_also_accepts_a_password(): void
    {
        $u = User::factory()->create();
        $this->enable2fa($u);
        $s = $this->freshSession();
        RecentStepUp::record($s, $u, 'web');
        $this->assertSame('totp', $s->get('auth.recent_step_up')['factor']);
        $this->assertTrue(RecentStepUp::holds($s, $u, 'web'));
        $this->assertTrue(RecentStepUp::holds($s, $u, 'web', [RecentStepUp::PASSWORD]), 'the stronger factor satisfies it');
    }

    public function test_a_proof_recorded_before_the_factor_existed_is_a_second_factor_one(): void
    {
        $u = User::factory()->create();
        $this->enable2fa($u);
        $s = $this->freshSession();
        RecentStepUp::record($s, $u, 'web');
        $legacy = $s->get('auth.recent_step_up');
        unset($legacy['factor']);
        $s->put('auth.recent_step_up', $legacy);
        $this->assertTrue(RecentStepUp::holds($s, $u, 'web'), 'in-flight sessions at deploy time keep their proof');

        // a legacy-shaped proof cannot pass for a password one : its fingerprint is the second factor's
        $v = User::factory()->create();
        $s2 = $this->freshSession();
        RecentStepUp::recordPassword($s2, $v, 'web');
        $p = $s2->get('auth.recent_step_up');
        unset($p['factor']);
        $s2->put('auth.recent_step_up', $p);
        $this->assertFalse(RecentStepUp::holds($s2, $v, 'web', [RecentStepUp::PASSWORD]));
    }

    public function test_an_unknown_factor_and_an_expired_window_are_refused(): void
    {
        $u = User::factory()->create();
        $s = $this->freshSession();
        RecentStepUp::recordPassword($s, $u, 'web');
        $p = $s->get('auth.recent_step_up');
        $s->put('auth.recent_step_up', ['factor' => 'sms'] + $p);
        $this->assertFalse(RecentStepUp::holds($s, $u, 'web', ['sms', RecentStepUp::PASSWORD]), 'never a factor the class does not know');

        RecentStepUp::recordPassword($s, $u, 'web');
        Carbon::setTestNow(now()->addSeconds(RecentStepUp::window()));
        $this->assertFalse(RecentStepUp::holds($s, $u, 'web', [RecentStepUp::PASSWORD]), 'strict window, no sliding');
    }
}
