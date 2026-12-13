<?php

namespace Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // ADR-974.3 — the booted application is this checkout's (once per process)
        \Tests\Support\CheckoutIsolation::enforceApplication(dirname(__DIR__), $this->app->basePath(), $this->app->configPath(), $this->app->databasePath('migrations'));
    }

    /**
     * W-HR-UX-5 (P5) — restaure l'état de mass-assignment après CHAQUE test.
     *
     * `Model::unguard()` bascule un flag STATIQUE GLOBAL (`Model::$unguarded`) qui survit d'un test
     * à l'autre dans le même process. Une vingtaine de tests appellent `unguard()` en setUp sans le
     * remettre → dès qu'un seul s'exécute, tous les modèles restent déguardés pour le reste de la
     * suite, ce qui faisait échouer en lot (mais pas en isolation) des tests vérifiant justement la
     * protection d'affectation de masse (NameSplitTest, InvoiceTaxExemptionTest…). Reguard systématique
     * ici = isolation garantie quel que soit l'ordre, sans toucher au comportement métier.
     */
    protected function tearDown(): void
    {
        // a real Stripe call attempted by this test — refused, maybe swallowed by a best-effort path — fails it (after the
        // normal cleanup below)
        $stripe = \Tests\Support\StripeNetworkGuard::take();
        Model::reguard();
        // ADR-956 — per-process static caches outlive the per-test database rollback : a test that changes a jobdomain
        // (e.g. its default_modules) leaked into the next ones (order-dependent CreationParity failure, ADR-798).
        \App\Core\Jobdomains\JobdomainPresetResolver::clearCache();
        \App\Core\Modules\Setup\PendingModuleAccess::flush();
        // ADR-962.81 (Q9) — the requirement authority is memoised per company id ; ids repeat after each rollback : a memo
        // from a previous test answered « position » for a new company (order-dependent Adr820PresetEngine failure).
        \App\Core\Requirements\RequirementAuthority::flush();
        \App\Core\Markets\PublicHolidays::flush(); // static calendar memo : a test reading « no calendar » must not leak into the next
        \App\Modules\Workforce\Organization\OrgProfileRegistry::flush(); // ADR-969 — the profiles memo made OrganizationPresetTest order-dependent
        parent::tearDown();
        if ($stripe !== []) {
            $this->fail('Real Stripe call(s) attempted by this test (fake the adapter\'s callStripe* seam) : '.implode(', ', $stripe));
        }
    }

    /**
     * ADR-969.7 — compares a value read back from a JSON column : same keys, same values, same types, whatever the KEY ORDER
     * (MySQL's JSON type normalises it ; SQLite keeps the text). Lists keep their order. Never for bytes that are hashed or
     * signed : those are compared as bytes.
     */
    protected function assertSameJsonContent(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame(self::sortKeysDeep($expected), self::sortKeysDeep($actual), $message);
    }

    private static function sortKeysDeep(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        $v = array_map([self::class, 'sortKeysDeep'], $v);
        if (! array_is_list($v)) {
            ksort($v);
        }

        return $v;
    }
}
