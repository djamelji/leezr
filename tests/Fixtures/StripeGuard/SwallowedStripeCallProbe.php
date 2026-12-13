<?php

namespace Tests\Fixtures\StripeGuard;

use Tests\TestCase;

/**
 * Counter-proof fixture for Tests\Feature\StripeNetworkGuardTest — NOT part of the suites (tests/Fixtures is outside
 * tests/Unit and tests/Feature) : run on its own in a separate PHPUnit process. A business path swallows the provider
 * exception ; the test body is green ; the guard must still fail the test.
 */
class SwallowedStripeCallProbe extends TestCase
{
    public function test_a_swallowed_real_call(): void
    {
        \Stripe\Stripe::setApiKey('sk_test_guard_probe');
        try {
            \Stripe\PaymentMethod::retrieve('pm_guard_probe'); // best-effort, exception absorbed
        } catch (\Throwable) {
        }
        $this->assertTrue(true);
    }
}
