<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\Support\StripeNetworkGuard;
use Tests\TestCase;

/** No test reaches Stripe : the call is refused, recorded, and fails the test even when a business path swallows it. */
class StripeNetworkGuardTest extends TestCase
{
    public function test_a_real_call_is_refused_and_recorded(): void
    {
        \Stripe\Stripe::setApiKey('sk_test_guard');
        try {
            \Stripe\PaymentMethod::retrieve('pm_guard');
            $this->fail('a real Stripe call went through');
        } catch (\Stripe\Exception\ApiConnectionException $e) {
            $this->assertStringContainsString('Real Stripe call refused in tests', $e->getMessage());
        }
        $this->assertSame(['GET /v1/payment_methods/pm_guard'], StripeNetworkGuard::take(), 'recorded (then cleared : this test stays green)');
    }

    public function test_a_swallowed_call_still_fails_its_test(): void
    {
        // a run of its own : never this run's id, storage tree or Redis prefix (its exit would delete this run's tree, ADR-966.29)
        $run = Process::path(base_path())->env(['APP_KEY' => config('app.key'), 'TEST_RUN_ID' => false, 'LARAVEL_STORAGE_PATH' => false, 'REDIS_PREFIX' => false])->timeout(120)
            ->run(['php', 'vendor/bin/phpunit', 'tests/Fixtures/StripeGuard/SwallowedStripeCallProbe.php']);
        $this->assertNotSame(0, $run->exitCode(), $run->output());
        $this->assertStringContainsString('Real Stripe call(s) attempted by this test', $run->output());
        $this->assertStringContainsString('GET /v1/payment_methods/pm_guard_probe', $run->output());
    }
}
