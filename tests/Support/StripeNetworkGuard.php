<?php

namespace Tests\Support;

/**
 * No test ever reaches Stripe. The SDK's HTTP client is replaced (tests/bootstrap.php) by this guard : it REFUSES the call
 * (like Http::preventStrayRequests for Laravel's client) AND records it — a business service that swallows provider
 * exceptions (a best-effort detach, a health check) must not let the test stay green : TestCase::tearDown fails the test
 * that attempted a real call. A test needing a provider answer fakes the adapter's callStripe* seam.
 */
final class StripeNetworkGuard implements \Stripe\HttpClient\ClientInterface
{
    /** @var list<string> real calls attempted since the last check */
    public static array $attempts = [];

    public static function install(): void
    {
        \Stripe\ApiRequestor::setHttpClient(new self);
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $call = strtoupper((string) $method).' '.parse_url((string) $absUrl, PHP_URL_PATH);
        self::$attempts[] = $call;

        throw new \Stripe\Exception\ApiConnectionException("Real Stripe call refused in tests : $call");
    }

    /** @return list<string> the attempts recorded, then forgotten */
    public static function take(): array
    {
        $attempts = self::$attempts;
        self::$attempts = [];

        return $attempts;
    }
}
