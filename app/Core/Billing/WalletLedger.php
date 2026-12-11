<?php

namespace App\Core\Billing;

use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Wallet ledger — credit/debit operations with SELECT FOR UPDATE locking.
 *
 * Source of truth: company_wallet_transactions.
 * cached_balance is recomputed on every write within the lock.
 *
 * Invariants:
 *   - cached_balance = SUM(credits) - SUM(debits)
 *   - cached_balance >= 0 (unless allow_negative_wallet)
 *   - Idempotency via idempotency_key (duplicate writes are silently skipped)
 */
class WalletLedger
{
    /**
     * Ensure a wallet exists for the company. Creates one if not.
     */
    public static function ensureWallet(Company $company, ?string $currency = null): CompanyWallet
    {
        return CompanyWallet::firstOrCreate(
            ['company_id' => $company->id],
            ['currency' => $currency ?? $company->market?->currency ?? config('billing.default_currency', 'EUR'), 'cached_balance' => 0],
        );
    }

    /**
     * Credit the wallet (money in).
     *
     * @return CompanyWalletTransaction The created transaction
     */
    public static function credit(
        Company $company,
        int $amount,
        string $sourceType,
        ?int $sourceId = null,
        ?string $description = null,
        ?string $actorType = null,
        ?int $actorId = null,
        ?string $idempotencyKey = null,
        ?array $metadata = null,
    ): CompanyWalletTransaction {
        if ($amount <= 0) {
            throw new RuntimeException('Credit amount must be positive.');
        }

        return static::record(
            company: $company,
            type: 'credit',
            amount: $amount,
            sourceType: $sourceType,
            sourceId: $sourceId,
            description: $description,
            actorType: $actorType,
            actorId: $actorId,
            idempotencyKey: $idempotencyKey,
            metadata: $metadata,
        );
    }

    /**
     * Debit the wallet (money out).
     *
     * @return CompanyWalletTransaction The created transaction
     *
     * @throws RuntimeException If insufficient balance and negative wallet disallowed
     */
    public static function debit(
        Company $company,
        int $amount,
        string $sourceType,
        ?int $sourceId = null,
        ?string $description = null,
        ?string $actorType = null,
        ?int $actorId = null,
        ?string $idempotencyKey = null,
        ?array $metadata = null,
    ): CompanyWalletTransaction {
        if ($amount <= 0) {
            throw new RuntimeException('Debit amount must be positive.');
        }

        return static::record(
            company: $company,
            type: 'debit',
            amount: $amount,
            sourceType: $sourceType,
            sourceId: $sourceId,
            description: $description,
            actorType: $actorType,
            actorId: $actorId,
            idempotencyKey: $idempotencyKey,
            metadata: $metadata,
        );
    }

    /**
     * Get the current balance for a company.
     */
    /**
     * ADR-962.94 — THE wallet-first rule : how much of the wallet an invoice of $total consumes. Read by
     * InvoiceIssuer::finalize (which debits it) and by the next-due projection (which only shows it).
     */
    public static function applicableCredit(Company $company, int $total): int
    {
        if (! PlatformBillingPolicy::instance()->auto_apply_wallet_credit || $total <= 0) {
            return 0;
        }

        return max(0, min(self::balance($company), $total));
    }

    public static function balance(Company $company): int
    {
        $wallet = CompanyWallet::where('company_id', $company->id)->first();

        return $wallet ? $wallet->cached_balance : 0;
    }

    /**
     * ADR-335: Compute FIFO allocation of wallet credits for a given debit amount.
     *
     * Walks through all credits (oldest first), consumes them with existing debits,
     * then allocates the new debit across remaining credit balances.
     *
     * @return array<int, array{amount: int, source_type: string, source_id: ?int, description: ?string, created_at: string}>
     */
    public static function computeFifoBreakdown(Company $company, int $debitAmount): array
    {
        $wallet = CompanyWallet::where('company_id', $company->id)->first();

        if (! $wallet || $debitAmount <= 0) {
            return [];
        }

        // All credits ordered FIFO
        $credits = CompanyWalletTransaction::where('wallet_id', $wallet->id)
            ->where('type', 'credit')
            ->orderBy('created_at')
            ->get();

        // All existing debits ordered FIFO (to consume credits)
        $debits = CompanyWalletTransaction::where('wallet_id', $wallet->id)
            ->where('type', 'debit')
            ->orderBy('created_at')
            ->get();

        // Track remaining balance per credit transaction
        $remaining = [];

        foreach ($credits as $credit) {
            $remaining[$credit->id] = [
                'balance' => $credit->amount,
                'source_type' => $credit->source_type,
                'source_id' => $credit->source_id,
                'description' => $credit->description,
                'created_at' => $credit->created_at?->toIso8601String(),
            ];
        }

        // Consume credits with existing debits (FIFO)
        foreach ($debits as $debit) {
            $toConsume = $debit->amount;

            foreach ($remaining as $creditId => &$entry) {
                if ($toConsume <= 0) {
                    break;
                }

                $consumed = min($toConsume, $entry['balance']);
                $entry['balance'] -= $consumed;
                $toConsume -= $consumed;

                if ($entry['balance'] <= 0) {
                    unset($remaining[$creditId]);
                }
            }

            unset($entry);
        }

        // Allocate the new debit across remaining credit balances
        $sources = [];
        $toAllocate = $debitAmount;

        foreach ($remaining as $entry) {
            if ($toAllocate <= 0) {
                break;
            }

            $allocated = min($toAllocate, $entry['balance']);

            $sources[] = [
                'amount' => $allocated,
                'source_type' => $entry['source_type'],
                'source_id' => $entry['source_id'],
                'description' => $entry['description'],
                'created_at' => $entry['created_at'],
            ];

            $toAllocate -= $allocated;
        }

        return $sources;
    }

    /**
     * Core write operation — always runs inside a DB transaction with row lock.
     *
     * Hard guard: system-initiated writes (actorType = 'system') MUST provide
     * an idempotency_key. Manual admin adjustments (actorType != 'system') may omit it.
     */
    private static function record(
        Company $company,
        string $type,
        int $amount,
        string $sourceType,
        ?int $sourceId,
        ?string $description,
        ?string $actorType,
        ?int $actorId,
        ?string $idempotencyKey,
        ?array $metadata,
    ): CompanyWalletTransaction {
        // Hard guard: automatic writes must be idempotent
        if ($actorType === 'system' && $idempotencyKey === null) {
            throw new RuntimeException(
                'System-initiated wallet writes must provide an idempotency_key.'
            );
        }

        return DB::transaction(function () use (
            $company, $type, $amount, $sourceType, $sourceId,
            $description, $actorType, $actorId, $idempotencyKey, $metadata,
        ) {
            // Idempotency check
            if ($idempotencyKey !== null) {
                $existing = CompanyWalletTransaction::where('idempotency_key', $idempotencyKey)->first();

                if ($existing) {
                    return $existing;
                }
            }

            // Ensure wallet exists
            $wallet = CompanyWallet::firstOrCreate(
                ['company_id' => $company->id],
                ['currency' => $company->market?->currency ?? config('billing.default_currency', 'EUR'), 'cached_balance' => 0],
            );

            // Lock the wallet row
            $wallet = CompanyWallet::where('id', $wallet->id)->lockForUpdate()->first();

            // ADR-964.5 — the same key written by a concurrent request that held the lock first : re-read it LOCKED (a plain
            // read returns this transaction's snapshot and would miss it → unique-key violation instead of « already done »)
            if ($idempotencyKey !== null
                && ($existing = CompanyWalletTransaction::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first())) {
                return $existing;
            }

            // Recompute actual balance from transactions
            // LOCKING reads (Billing Lot 6a) : inside a larger transaction a plain read returns the InnoDB snapshot taken at
            // its first read (REPEATABLE READ) and would miss a debit committed meanwhile → double allocation
            $credits = (int) CompanyWalletTransaction::where('wallet_id', $wallet->id)
                ->where('type', 'credit')->sharedLock()->sum('amount');
            $debits = (int) CompanyWalletTransaction::where('wallet_id', $wallet->id)
                ->where('type', 'debit')->sharedLock()->sum('amount');
            $computedBalance = $credits - $debits;

            // Self-heal cached_balance if drift detected
            if ($wallet->cached_balance !== $computedBalance) {
                $wallet->cached_balance = $computedBalance;
            }

            // Compute new balance
            $newBalance = $type === 'credit'
                ? $computedBalance + $amount
                : $computedBalance - $amount;

            // Enforce non-negative wallet (unless policy allows)
            if ($type === 'debit' && $newBalance < 0) {
                $policy = PlatformBillingPolicy::instance();

                if (! $policy->allow_negative_wallet) {
                    throw new RuntimeException(
                        "Insufficient wallet balance. Available: {$computedBalance}, requested debit: {$amount}."
                    );
                }
            }

            // Create transaction
            $transaction = CompanyWalletTransaction::create([
                'wallet_id' => $wallet->id,
                'type' => $type,
                'amount' => $amount,
                'balance_after' => $newBalance,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'description' => $description,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'idempotency_key' => $idempotencyKey,
                'metadata' => $metadata,
                'created_at' => now(),
            ]);

            // Update cached balance
            $wallet->update(['cached_balance' => $newBalance]);

            return $transaction;
        });
    }
}
