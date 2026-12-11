<?php

namespace App\Modules\Platform\Companies\Http;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\CompanyWalletTransaction;
use App\Core\Billing\ReadModels\CompanyBillingReadService;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;
use App\Modules\Platform\Companies\UseCases\ChangeCompanyPlanUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ADR-272: Platform admin billing actions — plan change + wallet.
 */
class CompanyBillingAdminController
{
    public function planChangePreview(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'plan_key' => ['required', 'string', Rule::in(PlanRegistry::keys())],
            'interval' => ['sometimes', 'string', 'in:monthly,yearly'],
        ]);

        $company = Company::findOrFail($id);
        // ADR-837 : the preview keeps the CURRENT interval unless another one is asked (never silently monthly)
        $preview = CompanyBillingReadService::planChangePreview(
            $company,
            $request->query('plan_key'),
            $request->query('interval') ?? ChangeCompanyPlanUseCase::currentInterval($company) ?? 'monthly',
        );

        if (! $preview) {
            return response()->json([
                'message' => 'No active subscription for this company.',
            ], 422);
        }

        return response()->json($preview);
    }

    public function updatePlan(Request $request, int $id, ChangeCompanyPlanUseCase $useCase): JsonResponse
    {
        $validated = $request->validate([
            'plan_key' => ['required', 'string', Rule::in(PlanRegistry::keys())],
            'interval' => ['sometimes', 'nullable', 'string', 'in:monthly,yearly'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:100'],
            // ADR-964.1 (E) — the nature of the intervention and its reason are mandatory and journalled
            'nature' => ['required', 'string', Rule::in(ChangeCompanyPlanUseCase::NATURES)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        // ADR-964.1 (E) — a gesture or a derogation is a FINANCIAL concession : it needs manage_billing as well (as refunds,
        // credit notes, write-offs) ; manage_companies alone only changes the offer on the normal financial conditions
        if ($validated['nature'] !== 'commercial' && ! $request->user()?->hasPermission('manage_billing')) {
            return response()->json(['message' => __('billing.platform_plan_change.concession_forbidden'), 'reason' => 'manage_billing_required'], 403);
        }
        $company = Company::findOrFail($id);

        try {
            // ADR-837 : same engine as the self-service — interval kept, policy timing, audited
            $intent = $useCase->execute($company, $validated['plan_key'], $validated['interval'] ?? null, $validated['idempotency_key'] ?? null,
                $validated['nature'], $validated['reason']);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return response()->json(['message' => __('billing.spend_in_progress'), 'reason' => 'spend_in_progress'], 409);
        }

        $company->refresh()->loadCount('memberships');

        return response()->json([
            'message' => $intent->isExecuted() ? 'Plan updated.' : 'Plan change scheduled.',
            'company' => $company,
            'intent' => $intent,
        ]);
    }

    public function adjustWallet(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:credit,debit'],
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
            // ADR-964.5 — one adjustment = one key (generated when the dialog opens) : a double submit, a retry after a
            // timeout or a replay credits once
            'idempotency_key' => ['required', 'string', 'max:64'], // stored as platform-wallet:{company}:{key} in a 100-char unique column
        ]);

        $company = Company::findOrFail($id);
        $key = 'platform-wallet:'.$company->id.':'.$validated['idempotency_key'];
        if ($existing = \App\Core\Billing\CompanyWalletTransaction::where('idempotency_key', $key)->first()) {
            return response()->json(['message' => 'Already applied.', 'replayed' => true, 'transaction' => $existing, 'balance' => $existing->balance_after]);
        }

        try {
            if ($validated['type'] === 'credit') {
                $transaction = WalletLedger::credit(
                    company: $company,
                    amount: $validated['amount'],
                    sourceType: 'admin_adjustment',
                    description: $validated['reason'],
                    actorType: 'admin',
                    actorId: auth()->id(),
                    idempotencyKey: $key,
                );
            } else {
                $transaction = WalletLedger::debit(
                    company: $company,
                    amount: $validated['amount'],
                    sourceType: 'admin_adjustment',
                    description: $validated['reason'],
                    actorType: 'admin',
                    actorId: auth()->id(),
                    idempotencyKey: $key,
                );
            }

            app(AuditLogger::class)->logPlatform(
                AuditAction::WALLET_ADMIN_CREDIT,
                'company',
                (string) $company->id,
                [
                    'diffBefore' => ['balance' => $transaction->balance_after - ($validated['type'] === 'credit' ? $validated['amount'] : -$validated['amount'])],
                    'diffAfter' => ['balance' => $transaction->balance_after],
                    'metadata' => [
                        'type' => $validated['type'],
                        'amount' => $validated['amount'],
                        'reason' => $validated['reason'],
                    ],
                ],
            );

            return response()->json([
                'message' => ucfirst($validated['type']).' applied.',
                'balance' => WalletLedger::balance($company),
                'transaction' => $transaction,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function walletHistory(int $id): JsonResponse
    {
        $company = Company::findOrFail($id);
        $wallet = $company->wallet;

        if (! $wallet) {
            return response()->json(['transactions' => [], 'total' => 0]);
        }

        $transactions = CompanyWalletTransaction::where('wallet_id', $wallet->id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'type' => $t->type,
                'amount' => $t->amount,
                'balance_after' => $t->balance_after,
                'source_type' => $t->source_type,
                'description' => $t->description,
                'actor_type' => $t->actor_type,
                'created_at' => $t->created_at,
            ]);

        return response()->json([
            'transactions' => $transactions,
            'total' => $transactions->count(),
        ]);
    }
}
