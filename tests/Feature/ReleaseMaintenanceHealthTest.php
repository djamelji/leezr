<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Release runbook (B3) — the PROD deployment runs inside `php artisan down` : the pipeline's health probe `/up` must still
 * answer 200 (it reports the application boots), while every other request stays in maintenance.
 */
class ReleaseMaintenanceHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->app->maintenanceMode()->deactivate();
        parent::tearDown();
    }

    public function test_the_health_probe_answers_during_the_maintenance_window_and_nothing_else_does(): void
    {
        $this->app->maintenanceMode()->activate(['time' => time(), 'retry' => null, 'refresh' => null, 'secret' => null, 'status' => 503, 'template' => null, 'except' => []]);

        $this->get('/up')->assertOk();
        $this->getJson('/api/public/theme')->assertStatus(503);
        $this->postJson('/api/login', ['email' => 'x@y.test', 'password' => 'nope'])->assertStatus(503);
    }
}
