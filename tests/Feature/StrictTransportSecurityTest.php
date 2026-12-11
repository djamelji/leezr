<?php

namespace Tests\Feature;

use App\Http\Middleware\StrictTransportSecurity;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** SSL diagnostic (2026-12-11) — HSTS on the web pages : production + HTTPS only. */
class StrictTransportSecurityTest extends TestCase
{
    private function serve(string $env, bool $secure): Response
    {
        $this->app['env'] = $env;
        $request = Request::create(($secure ? 'https' : 'http').'://leezr.com/login');

        return (new StrictTransportSecurity)->handle($request, fn () => new Response('ok'));
    }

    public function test_hsts_only_in_production_over_https(): void
    {
        $this->assertSame('max-age=31536000; includeSubDomains', $this->serve('production', true)->headers->get('Strict-Transport-Security'));
        $this->assertNull($this->serve('production', false)->headers->get('Strict-Transport-Security'), 'never over plain HTTP');
        $this->assertNull($this->serve('staging', true)->headers->get('Strict-Transport-Security'), 'never locks DEV');
        $this->assertNull($this->serve('local', true)->headers->get('Strict-Transport-Security'), 'never locks a local host');
    }

    public function test_web_pages_carry_the_middleware(): void
    {
        $this->assertContains(StrictTransportSecurity::class, app('router')->getMiddlewareGroups()['web'] ?? []);
    }
}
