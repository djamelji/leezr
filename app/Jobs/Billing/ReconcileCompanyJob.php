<?php

namespace App\Jobs\Billing;

use App\Core\Billing\ReconciliationEngine;
use App\Core\Queue\RoutesQueue;
use App\Core\Tenancy\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Reconcile a single company's payments with Stripe.
 *
 * Dispatched by `billing:reconcile --async`.
 * Rate limited to avoid hitting Stripe API limits.
 *
 * ADR-733.1 (P0-D.1) : job MONO-TENANT → s'exécute sous le contexte de SA company (InteractsWithTenant),
 * garantissant l'isolation en worker même si la logique interne oublie un filtre explicite.
 */
class ReconcileCompanyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, InteractsWithTenant, Queueable, RoutesQueue, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly int $companyId,
        public readonly bool $autoRepair = false,
    ) {
        $this->routeTo('billing-slow'); // ADR-973 — queue + connection of its execution profile
        $this->onTenant($companyId);
    }

    public function middleware(): array
    {
        return [new RateLimited('billing-reconcile')];
    }

    public function handle(): void
    {
        Log::channel('billing')->info('[reconcile-job] Processing company', [
            'company_id' => $this->companyId,
        ]);

        try {
            $this->runInTenant(fn () => ReconciliationEngine::reconcile(
                companyId: $this->companyId,
                dryRun: false,
                autoRepair: $this->autoRepair,
            ));
        } catch (\Throwable $e) {
            Log::channel('billing')->error('[reconcile-job] Failed for company', [
                'company_id' => $this->companyId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical('[billing] ReconcileCompanyJob permanently failed', [
            'company_id' => $this->companyId,
            'error' => $exception->getMessage(),
        ]);
    }
}
