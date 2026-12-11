<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-964.5 — outside production a LIVE Stripe key is never used, whatever its source (config, copied database). */
class StripeLiveSafeguardTest extends TestCase
{
    use RefreshDatabase;

    private function resolve(): ?string
    {
        $m = new \ReflectionMethod(StripePaymentAdapter::class, 'resolveSecretKey');

        return $m->invoke(app(StripePaymentAdapter::class));
    }

    public function test_a_live_key_is_refused_outside_production(): void
    {
        config(['billing.stripe.secret' => 'sk_live_recipe_fake']);
        $this->expectException(\RuntimeException::class);
        $this->resolve();
    }

    public function test_a_restricted_live_key_is_refused_too(): void
    {
        config(['billing.stripe.secret' => 'rk_live_recipe_fake']);
        $this->expectException(\RuntimeException::class);
        $this->resolve();
    }

    public function test_a_test_key_is_used(): void
    {
        config(['billing.stripe.secret' => 'sk_test_recipe_fake']);
        $this->assertSame('sk_test_recipe_fake', $this->resolve());
    }

    public function test_production_uses_its_live_key(): void
    {
        $this->app['env'] = 'production';
        config(['billing.stripe.secret' => 'sk_live_recipe_fake']);
        $this->assertSame('sk_live_recipe_fake', $this->resolve());
    }
}
