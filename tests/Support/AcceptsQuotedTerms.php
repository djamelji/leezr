<?php

namespace Tests\Support;

/**
 * MF-3A — a paid signup or activation carries the fingerprint of the terms the screen showed (strict server-side
 * consent). Tests go through the same path as the screen : the public estimate / the company quote first, then the call.
 */
trait AcceptsQuotedTerms
{
    /**
     * The registration payload with the fingerprint of its terms — the registration's own computation (SignupOffer::quote,
     * coupon validated like the estimate). The HTTP estimate itself is covered by MF3ACommercialAuthorityTest.
     */
    protected function withAcceptedTerms(array $payload): array
    {
        $plan = $payload['plan_key'] ?? 'starter';
        $interval = $payload['billing_interval'] ?? 'monthly';
        if (! \App\Core\Plans\Plan::where('key', $plan)->exists()) {
            return $payload;
        }
        $coupon = null;
        if (! empty($payload['coupon_code'])) {
            $check = app(\App\Modules\Core\Billing\Services\CouponService::class)->validate($payload['coupon_code'], new \App\Core\Models\Company, $plan, $interval);
            $coupon = $check['valid'] ? $check['coupon'] : null;
        }
        $market = (string) \App\Core\Companies\CompanyProvisioner::resolveMarketKey($payload['market_key'] ?? null);
        $quote = \App\Core\Modules\SignupOffer::quote((string) ($payload['jobdomain_key'] ?? ''), $plan, $interval, $market, $payload['addon_keys'] ?? [], $coupon);

        return $payload + ['quote_hash' => $quote['hash']];
    }

    /** The fingerprint of a signup's terms, for tests calling RegisterCompanyUseCase directly. */
    protected function signupQuoteHash(string $jobdomainKey, string $planKey, string $interval = 'monthly', array $addonKeys = [], ?string $marketKey = null): string
    {
        $market = (string) \App\Core\Companies\CompanyProvisioner::resolveMarketKey($marketKey);

        return \App\Core\Modules\SignupOffer::quote($jobdomainKey, $planKey, $interval, $market, $addonKeys, null)['hash'];
    }

    /** The fingerprint of the company quote for this module (what the purchase dialog sends back). */
    protected function acceptedQuoteHash(string $moduleKey, ?string $effectiveAt = null): ?string
    {
        return $this->getJson('/api/modules/quote?keys[]='.$moduleKey.($effectiveAt ? '&effective_at='.$effectiveAt : ''))->json('quote_hash');
    }

    /** The same fingerprint computed server-side (no request : the acting user and headers stay as they are). */
    protected function termsHash(\App\Core\Models\Company $company, string $moduleKey, ?\Carbon\CarbonInterface $effectiveAt = null): ?string
    {
        return \App\Core\Billing\SpendIntents\ModuleSpendQuote::terms($company, $moduleKey, $effectiveAt)['hash'] ?? null;
    }
}
