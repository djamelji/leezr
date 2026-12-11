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

    /** Every Stripe API call of the application goes through the adapter, hence through the guarded resolveSecretKey. */
    public function test_no_stripe_api_call_bypasses_the_adapter(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php' || str_ends_with($f->getPathname(), 'Adapters/StripePaymentAdapter.php')) {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            if (preg_match('/Stripe\\\\Stripe::setApiKey|new\s+\\\\?Stripe\\\\StripeClient|\\\\Stripe\\\\(?!Exception\\\\|Webhook\b|Event\b)[A-Z]\w+::(create|retrieve|all|update|search)\(|api\.stripe\.com\/v1/', $src)) {
                $offenders[] = str_replace(base_path().'/', '', $f->getPathname());
            }
        }
        $this->assertSame([], $offenders);
    }

    public function test_production_uses_its_live_key(): void
    {
        $this->app['env'] = 'production';
        config(['billing.stripe.secret' => 'sk_live_recipe_fake']);
        $this->assertSame('sk_live_recipe_fake', $this->resolve());
    }
}
