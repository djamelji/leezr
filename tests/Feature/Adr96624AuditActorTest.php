<?php

namespace Tests\Feature;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-966.24 — the Company audit log never guesses who acted : an explicit actor (even « nobody ») is kept, a Platform
 * operator is never recorded as a Company user, and an unattended process is the system.
 */
class Adr96624AuditActorTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Journal', 'slug' => 'journal', 'jobdomain_key' => 'logistique']);
    }

    private function log(array $options = []): array
    {
        $this->app->forgetInstance(AuditLogger::class);
        $log = app(AuditLogger::class)->logCompany($this->company->id, 'test.action', null, null, $options);

        return [$log->actor_id, $log->actor_type];
    }

    public function test_an_explicit_nobody_is_never_replaced_by_the_request_user(): void
    {
        $user = User::factory()->create();
        $this->app['request']->setUserResolver(fn ($guard = null) => $guard === 'platform' ? null : $user);
        $this->assertSame([null, 'system'], $this->log(['actorId' => null]), 'a job triggered in a request is not the person');
        $this->assertSame([null, 'platform'], $this->log(['actorId' => null, 'actorType' => 'platform']));
        $this->assertSame([$user->id, 'user'], $this->log(), 'the Company user of the request');
    }

    public function test_a_platform_operator_is_never_recorded_as_a_company_user(): void
    {
        $operator = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Era', 'email' => 'op-audit@leezr.test', 'password' => bcrypt('x')]);
        $this->app['request']->setUserResolver(fn ($guard = null) => $operator); // auth:platform made it the route's guard
        $this->assertSame([$operator->id, 'platform'], $this->log());
    }

    public function test_an_unattended_process_is_the_system(): void
    {
        $this->assertSame([null, 'system'], $this->log());
    }
}
