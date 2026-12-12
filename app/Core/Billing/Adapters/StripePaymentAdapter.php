<?php

namespace App\Core\Billing\Adapters;

use App\Core\Billing\BillingCheckoutSession;
use App\Core\Billing\BillingExpectedConfirmation;
use App\Core\Billing\CheckoutResult;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\Contracts\PaymentProviderAdapter;
use App\Core\Billing\DTOs\HealthResult;
use App\Core\Billing\DTOs\WebhookHandlingResult;
use App\Core\Billing\Invoice;
use App\Core\Billing\PaymentPolicy;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Stripe\StripeEventProcessor;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Plans\Plan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Stripe payment adapter — SDK live (ADR-137/138/139/140/222).
 *
 * Stripe is a payment rail only — no Stripe Subscriptions/Invoices.
 * Local billing engine is master; Stripe handles checkout + collection.
 *
 * Rate limiting: per-company isolation (ADR-140 D3d).
 */
class StripePaymentAdapter implements PaymentProviderAdapter
{
    private const RATE_LIMIT_MAX = 50;
    private const RATE_LIMIT_DECAY = 60;

    public function key(): string
    {
        return 'stripe';
    }

    public function availableMethods(): array
    {
        return ['card', 'sepa_debit'];
    }

    public function healthCheck(): HealthResult
    {
        $this->setApiKey();

        try {
            \Stripe\Balance::retrieve();

            return new HealthResult('healthy');
        } catch (\Throwable $e) {
            return new HealthResult('down', $e->getMessage());
        }
    }

    /**
     * ADR-302: Embedded payment — SetupIntent instead of Checkout Session redirect.
     *
     * For paid no-trial: creates pending_payment subscription + SetupIntent (card only).
     * For trial: subscription already exists, just creates SetupIntent (card + SEPA).
     */
    public function createCheckout(Company $company, string $planKey, string $interval = 'monthly'): CheckoutResult
    {
        $this->setApiKey();

        // Billing Lot 6b (H) — the whole checkout (subscription, Stripe customer, SetupIntent) under the company's spend
        // lock : simultaneous checkouts are SERIALISED, the next one reuses the subscription and — same Stripe idempotency
        // key, called after the first completed — receives the same SetupIntent (Stripe refuses a key used concurrently).
        // No DB transaction is open during the provider calls.
        return \App\Core\Billing\DeferredPaymentPolicy::spendLock($company, fn () => $this->createCheckoutLocked($company, $planKey, $interval));
    }

    private function createCheckoutLocked(Company $company, string $planKey, string $interval): CheckoutResult
    {

        // two simultaneous checkouts share ONE subscription (the running trial/active one, or the identical pending_payment
        // one) — never a second current subscription (the unique (company_id, is_current) key answered a raw 500)
        [$subscription, $existingSub] = (function () use ($company, $planKey, $interval) {
            $existingSub = Subscription::where('company_id', $company->id)
                ->where('plan_key', $planKey)
                ->whereIn('status', ['trialing', 'active'])
                ->latest()
                ->first();
            if ($existingSub) {
                return [$existingSub, $existingSub]; // trial : just collect payment method for future billing
            }

            // Lot 6b step 2 — a DIFFERENT pending subscription about to be replaced : no payment may be moving on it (its open
            // first-period spends are cancelled at the provider first — outside any transaction — or the checkout is refused)
            $replaced = Subscription::where('company_id', $company->id)->where('is_current', 1)->where('status', 'pending_payment')
                ->where(fn ($q) => $q->where('plan_key', '!=', $planKey)->orWhere('interval', '!=', $interval))->value('id');
            if ($replaced) {
                \App\Core\Billing\SpendIntents\SpendIntentService::releaseSubscriptionSpends($company, (int) $replaced);
            }

            return [DB::transaction(function () use ($company, $planKey, $interval) {
                $pending = Subscription::where('company_id', $company->id)->where('is_current', 1)->where('status', 'pending_payment')
                    ->where('plan_key', $planKey)->where('interval', $interval)->lockForUpdate()->first();
                if ($pending) {
                    return $pending;
                }
                Subscription::supersedeCurrent($company->id);

                return Subscription::create([
                    'company_id' => $company->id,
                    'plan_key' => $planKey,
                    'interval' => $interval,
                    'status' => 'pending_payment',
                    'provider' => 'stripe',
                    'is_current' => 1,
                    'current_period_start' => now(),
                    'current_period_end' => $interval === 'yearly' ? now()->addYear() : now()->addMonth(),
                ]);
            }), null];
        })();

        // ADR-328: Use registration-scoped method — sepa_requires_trial only applies here
        $allowedMethods = PaymentPolicy::allowedMethodsForRegistration(
            planKey: $planKey,
            interval: $interval ?? 'monthly',
            marketKey: $company->market_key ?? 'fr',
        );

        // Ensure Stripe customer exists
        $stripeCustomer = $this->ensureStripeCustomer($company);

        // Create SetupIntent for embedded Stripe Elements
        $si = $this->callStripeCreateSetupIntent([
            'customer' => $stripeCustomer->provider_customer_id,
            'usage' => 'off_session',
            'payment_method_types' => $allowedMethods,
            'metadata' => [
                'company_id' => (string) $company->id,
                'subscription_id' => (string) $subscription->id,
                'plan_key' => $planKey,
            ],
        ], ['idempotency_key' => 'billing:checkout_si:'.$subscription->id.':'.implode(',', $allowedMethods).':'.now()->format('YmdH')]); // Lot 6b (H) : simultaneous checkouts → ONE SetupIntent

        // ADR-228: Track expected webhook confirmation
        BillingExpectedConfirmation::create([
            'company_id' => $company->id,
            'provider_key' => 'stripe',
            'expected_event_type' => 'setup_intent.succeeded',
            'provider_reference' => $si->id,
            'expected_by' => now()->addMinutes(30),
        ]);

        return new CheckoutResult(
            mode: 'embedded',
            subscriptionId: $subscription->id,
            clientSecret: $si->client_secret,
            publishableKey: $this->resolvePublishableKey(),
            trialChargeTiming: $existingSub ? PlatformBillingPolicy::instance()->trial_charge_timing : null,
            allowedPaymentMethods: $allowedMethods,
        );
    }

    public function handleCallback(array $payload, string $signature): ?array
    {
        return null;
    }

    public function cancelSubscription(Subscription $subscription): void
    {
        DB::transaction(function () use ($subscription) {
            $subscription = Subscription::where('id', $subscription->id)
                ->lockForUpdate()->first();

            if ($subscription->status === 'cancelled') {
                return; // idempotent
            }

            \App\Core\Billing\SubscriptionLifecycle::because('gateway', fn () => $subscription->update([ // ADR-968.2
                'status' => 'cancelled',
                'is_current' => null,
            ]));
        });
    }

    public function handleWebhookEvent(array $payload, array $headers): WebhookHandlingResult
    {
        return app(StripeEventProcessor::class)->process($payload);
    }

    public function collectInvoice(Invoice $invoice, Company $company, array $metadata = []): array
    {
        // ADR-328 S4: Block SEPA payments without explicit mandate acceptance (before any Stripe call)
        $defaultPm = CompanyPaymentProfile::where('company_id', $company->id)
            ->where('is_default', true)
            ->first();

        if ($defaultPm && $defaultPm->method_key === 'sepa_debit') {
            if (empty($defaultPm->metadata['mandate_accepted_at'])) {
                return [
                    'provider_payment_id' => null,
                    'amount' => $invoice->amount_due,
                    'status' => 'failed',
                    'raw_response' => ['error' => 'SEPA mandate not accepted.'],
                ];
            }
        }

        $this->enforceRateLimit($company->id);
        $this->setApiKey();

        $stripeCustomerId = CompanyPaymentCustomer::where('provider_key', 'stripe')
            ->where('company_id', $company->id)
            ->first()
            ?->provider_customer_id;

        if (! $stripeCustomerId) {
            return [
                'provider_payment_id' => null,
                'amount' => $invoice->amount_due,
                'status' => 'failed',
                'raw_response' => ['error' => 'No Stripe customer found.'],
            ];
        }

        // ADR-737: off_session charge MUST carry an explicit payment_method — a PaymentIntent does NOT
        // inherit `invoice_settings.default_payment_method`. Resolve the company's default stripe PM and
        // pass it explicitly (sans PM → échec propre, jamais de PI sans moyen de paiement).
        $paymentMethodId = ($defaultPm && $defaultPm->provider_key === 'stripe')
            ? $defaultPm->provider_payment_method_id
            : null;

        if (! $paymentMethodId) {
            return [
                'provider_payment_id' => null,
                'amount' => $invoice->amount_due,
                'status' => 'failed',
                'raw_response' => ['error' => 'No default payment method for customer.'],
            ];
        }

        try {
            // Idempotency key stable (collect_invoice_{id}) → un retry réutilise le même PaymentIntent
            // côté Stripe : pas de double encaissement.
            $intent = $this->callWithRetry(fn () => $this->callStripeCreatePaymentIntentWithMethod(
                $invoice->amount_due,
                strtoupper($invoice->currency ?? config('billing.default_currency', 'EUR')),
                $stripeCustomerId,
                $paymentMethodId,
                array_merge([
                    'invoice_id' => (string) $invoice->id,
                    'company_id' => (string) $company->id,
                ], $metadata),
                ['idempotency_key' => static::attemptKey("collect_invoice_{$invoice->id}", $metadata['attempt'] ?? null, $invoice->amount_due)],
            ));

            // ADR-228: Track expected webhook confirmation
            $intentId = $intent->id ?? null;
            if ($intent->status !== 'succeeded' && $intentId) {
                BillingExpectedConfirmation::create([
                    'company_id' => $company->id,
                    'provider_key' => 'stripe',
                    'expected_event_type' => 'payment_intent.succeeded',
                    'provider_reference' => $intentId,
                    'expected_by' => now()->addMinutes(30),
                ]);
            }

            return [
                'provider_payment_id' => $intent->id,
                'amount' => $intent->amount_received ?? $intent->amount,
                'status' => static::intentOutcome($intent->status),
                'raw_response' => $intent->toArray(),
            ];
        } catch (\Stripe\Exception\RateLimitException $e) {
            return [
                'provider_payment_id' => null,
                'amount' => $invoice->amount_due,
                'status' => 'rate_limited',
                'raw_response' => ['error' => $e->getMessage()],
            ];
        } catch (\Stripe\Exception\CardException $e) {
            // ADR-737: off_session peut exiger une authentification (SCA). On NE marque JAMAIS payé ;
            // si un PaymentIntent en requires_action existe, on le trace pour la confirmation ultérieure
            // (webhook / relance on-session). Les autres déclins retombent aussi en 'failed' (→ dunning).
            $err = $e->getError();
            $piId = $err->payment_intent->id ?? null;
            $authRequired = ($err->code ?? null) === 'authentication_required';
            if ($piId) {
                BillingExpectedConfirmation::create([
                    'company_id' => $company->id,
                    'provider_key' => 'stripe',
                    'expected_event_type' => 'payment_intent.succeeded',
                    'provider_reference' => $piId,
                    'expected_by' => now()->addMinutes(30),
                ]);
            }

            return [
                'provider_payment_id' => $piId,
                'amount' => $invoice->amount_due,
                'status' => $authRequired ? 'requires_action' : 'failed',
                'raw_response' => ['error' => $e->getMessage(), 'code' => $err->code ?? null],
                'code' => $err->code ?? null,
                'decline_code' => $err->decline_code ?? null,
                'advice_code' => $err->advice_code ?? null,
                'payment_method_id' => $paymentMethodId,
            ];
        } catch (\Stripe\Exception\ApiErrorException $e) {
            return [
                'provider_payment_id' => null,
                'amount' => $invoice->amount_due,
                'status' => 'failed',
                'raw_response' => ['error' => $e->getMessage()],
            ];
        }
    }

    /**
     * Charge an invoice using a specific payment method.
     * Used by DunningEngine for fallback across multiple saved methods.
     */
    public function chargeInvoiceWithPaymentMethod(Invoice $invoice, string $paymentMethodId, ?int $amount = null, ?string $attempt = null): array
    {
        $company = $invoice->company;
        $this->enforceRateLimit($company->id);
        $this->setApiKey();

        $stripeCustomerId = CompanyPaymentCustomer::where('provider_key', 'stripe')
            ->where('company_id', $company->id)
            ->first()
            ?->provider_customer_id;

        if (! $stripeCustomerId) {
            return ['status' => 'failed', 'error' => 'No Stripe customer found.'];
        }

        $chargeAmount = $amount ?? $invoice->amount_due;

        try {
            $intent = $this->callWithRetry(fn () => $this->callStripeCreatePaymentIntentWithMethod(
                $chargeAmount,
                strtoupper($invoice->currency ?? config('billing.default_currency', 'EUR')),
                $stripeCustomerId,
                $paymentMethodId,
                [
                    'invoice_id' => (string) $invoice->id,
                    'company_id' => (string) $company->id,
                    'fallback' => 'true',
                ],
                ['idempotency_key' => static::attemptKey("billing:invoice:{$invoice->id}:charge:{$paymentMethodId}", $attempt, $chargeAmount)],
            ));

            return [
                'provider_payment_id' => $intent->id,
                'amount' => $intent->amount_received ?? $intent->amount,
                'status' => static::intentOutcome($intent->status),
            ];
        } catch (\Stripe\Exception\RateLimitException $e) {
            return ['status' => 'rate_limited', 'error' => $e->getMessage()];
        } catch (\Stripe\Exception\CardException $e) {
            // ADR-962.48 (F2b) — a decline still created a PaymentIntent : return its id so the attempt is recorded ONCE
            // (the payment_intent.payment_failed webhook updates the same row instead of adding a second one).
            $err = $e->getError();

            return [
                'provider_payment_id' => $err->payment_intent->id ?? null,
                'amount' => $chargeAmount,
                'status' => ($err->code ?? null) === 'authentication_required' ? 'requires_action' : 'failed',
                'error' => $e->getMessage(),
                // ADR-962.51 (F2e) — what the refusal says about the method (DeclineClassifier)
                'code' => $err->code ?? null,
                'decline_code' => $err->decline_code ?? null,
                'advice_code' => $err->advice_code ?? null,
            ];
        } catch (\Stripe\Exception\ApiErrorException $e) {
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    /**
     * ADR-962.48 (F2c) — the Stripe idempotency key identifies ONE attempt. Without an attempt identity the historical key
     * is kept (registration, manual paths). With one (« auto » at renewal, « dunning:N » for the claimed retry N), a new
     * attempt is really executed while a technical replay of the same attempt (same N, same amount, same method)
     * reuses the same key — even after a restart, since N is the retry_count persisted and claimed under lock.
     */
    public static function attemptKey(string $base, ?string $attempt, int $amount): string
    {
        return $attempt === null || $attempt === '' ? $base : "{$base}:{$attempt}:{$amount}";
    }

    /** ADR-962.48 — a PaymentIntent still `processing` (SEPA) is not a failure : the webhook finalizes it. */
    public static function intentOutcome(?string $status): string
    {
        return match ($status) {
            'succeeded' => 'succeeded',
            'processing' => 'processing',
            'requires_action' => 'requires_action',
            default => 'failed',
        };
    }

    public function refund(string $providerPaymentId, int $amount, array $metadata = []): array
    {
        $companyId = (int) ($metadata['company_id'] ?? 0) ?: null;
        try {
            $this->enforceRateLimit($companyId);
        } catch (\RuntimeException $e) {
            throw new \App\Core\Billing\Exceptions\RefundRejected($e->getMessage(), 'rate_limited'); // never sent
        }
        $this->setApiKey();

        try {
            // ADR-962.96 — the OPERATION's key : two legitimate partial refunds of the same amount are two refunds (the old
            // payment+amount key made Stripe replay the first one while two credit notes were written locally)
            $idempotencyKey = ! empty($metadata['idempotency_key'])
                ? 'billing:refund:'.$metadata['idempotency_key']
                : "billing:refund:{$providerPaymentId}:{$amount}";
            $refund = $this->callStripeRefund($providerPaymentId, $amount, $metadata, [
                'idempotency_key' => $idempotencyKey,
            ]);

            return [
                'provider_refund_id' => $refund->id,
                'amount' => $refund->amount,
                'status' => $refund->status,
                'raw_response' => $refund->toArray(),
            ];
        } catch (\Stripe\Exception\InvalidRequestException|\Stripe\Exception\CardException|\Stripe\Exception\PermissionException|\Stripe\Exception\AuthenticationException $e) {
            // ADR-962.97 — Stripe answered and refused : definitive (e.g. charge_already_refunded, amount too large)
            throw new \App\Core\Billing\Exceptions\RefundRejected("Stripe refund refused: {$e->getMessage()}", $e->getStripeCode());
        } catch (\Stripe\Exception\ApiErrorException $e) {
            // connection / server error : the outcome is UNKNOWN — the caller keeps the operation requested
            throw new \RuntimeException("Stripe refund failed: {$e->getMessage()}");
        }
    }

    public function verifyWebhookSignature(string $rawBody, array $headers): void
    {
        $sigHeader = $headers['stripe-signature'][0]
            ?? $headers['Stripe-Signature'][0]
            ?? $headers['stripe-signature']
            ?? $headers['Stripe-Signature']
            ?? '';

        $secret = config('billing.stripe.webhook_secret');

        // Fallback to DB credentials (admin UI)
        if (! $secret) {
            $module = \App\Core\Billing\PlatformPaymentModule::where('provider_key', 'stripe')->first();
            $secret = $module?->credentials['webhook_secret'] ?? null;
        }

        if (! $secret) {
            throw new \RuntimeException('Stripe webhook secret not configured.');
        }

        try {
            \Stripe\Webhook::constructEvent($rawBody, $sigHeader, $secret, 300);
        } catch (\UnexpectedValueException $e) {
            throw new \RuntimeException('Invalid webhook payload.');
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            throw new \RuntimeException('Invalid webhook signature.');
        }
    }

    // ── Reconciliation ──────────────────────────────────

    /**
     * List PaymentIntents for a company from Stripe (last N days).
     * Rate-limited per company. Auto-paginates.
     *
     * @return array[] Normalized list of payment intents
     */
    public function listPaymentIntents(int $companyId, int $sinceTimestamp): array
    {
        $this->enforceRateLimit($companyId);
        $this->setApiKey();

        $stripeCustomerId = CompanyPaymentCustomer::where('provider_key', 'stripe')
            ->where('company_id', $companyId)
            ->first()
            ?->provider_customer_id;

        if (! $stripeCustomerId) {
            return [];
        }

        $intents = $this->callStripeListPaymentIntents($stripeCustomerId, $sinceTimestamp);

        return array_map(fn ($pi) => [
            'id' => $pi->id,
            'amount' => $pi->amount,
            'status' => $pi->status,
            'metadata' => $pi->metadata?->toArray() ?? [],
            'created' => $pi->created,
            'charges' => collect($pi->charges?->data ?? [])->map(fn ($c) => [
                'refunded' => $c->refunded,
                'amount_refunded' => $c->amount_refunded,
            ])->all(),
        ], $intents);
    }

    // ── SetupIntent & Payment Method (ADR-225) ──────────

    public function createSetupIntent(Company $company, string $methodType = 'card'): array
    {
        $this->enforceRateLimit($company->id);
        $this->setApiKey();

        $stripeCustomer = $this->ensureStripeCustomer($company);

        $params = [
            'customer' => $stripeCustomer->provider_customer_id,
            'usage' => 'off_session',
            'payment_method_types' => [$methodType],
            'metadata' => ['company_id' => (string) $company->id],
        ];

        $opts = ['idempotency_key' => 'billing:setup_intent:' . $company->id . ':' . $methodType . ':' . now()->format('Y-m-d-H-i-s') . ':' . Str::random(8)];

        try {
            $si = $this->callStripeCreateSetupIntent($params, $opts);
        } catch (\Throwable $e) {
            Log::error('[billing] Stripe SetupIntent failed', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        // ADR-228: Track expected webhook confirmation
        $siId = $si->id ?? null;
        if ($siId) {
            BillingExpectedConfirmation::create([
                'company_id' => $company->id,
                'provider_key' => 'stripe',
                'expected_event_type' => 'setup_intent.succeeded',
                'provider_reference' => $siId,
                'expected_by' => now()->addMinutes(30),
            ]);
        }

        return [
            'client_secret' => $si->client_secret,
            'setup_intent_id' => $si->id ?? null,
        ];
    }

    public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): void
    {
        $this->setApiKey();

        $this->callStripeUpdateCustomer($customerId, [
            'invoice_settings' => [
                'default_payment_method' => $paymentMethodId,
            ],
        ]);
    }

    public function retrievePaymentMethod(string $paymentMethodId)
    {
        $this->setApiKey();

        return $this->callStripeRetrievePaymentMethod($paymentMethodId);
    }

    public function detachPaymentMethod(string $paymentMethodId): void
    {
        $this->setApiKey();

        $this->callStripeDetachPaymentMethod($paymentMethodId);
    }

    // ── On-session PaymentIntent (ADR-257) ──────────────

    /**
     * Create a PaymentIntent for on-session payment (user present).
     * Unlike collectInvoice(), this is NOT auto-confirmed — the frontend
     * confirms via Stripe Payment Element which supports card, Apple Pay, etc.
     */
    public function createOnSessionPaymentIntent(
        int $amount,
        string $currency,
        Company $company,
        array $metadata = [],
    ): \Stripe\PaymentIntent {
        $this->enforceRateLimit($company->id);
        $this->setApiKey();

        $stripeCustomer = $this->ensureStripeCustomer($company);

        $idempotencyKey = 'billing:on_session_pi:' . $company->id . ':' . $amount . ':' . md5(json_encode($metadata));

        // ADR-325: Resolve allowed methods via PaymentPolicy
        $allowedMethods = PaymentPolicy::allowedMethods($company);

        return $this->callStripeCreateOnSessionPaymentIntent(
            $amount,
            $currency,
            $stripeCustomer->provider_customer_id,
            $metadata,
            ['idempotency_key' => $idempotencyKey],
            $allowedMethods,
        );
    }

    // ── Protected wrappers (testable) ────────────────────

    protected function callStripeCreateCheckoutSession(array $params, array $opts = [])
    {
        return \Stripe\Checkout\Session::create($params, $opts);
    }

    protected function callStripeCreateCustomer(Company $company, array $opts = [])
    {
        return \Stripe\Customer::create([
            'name' => $company->name,
            'metadata' => ['company_id' => (string) $company->id],
        ], $opts);
    }

    protected function callStripeCreatePaymentIntent(int $amount, string $currency, string $customerId, array $metadata, array $opts = [])
    {
        return \Stripe\PaymentIntent::create([
            'amount' => $amount,
            'currency' => strtolower($currency),
            'customer' => $customerId,
            'confirm' => true,
            'off_session' => true,
            'metadata' => $metadata,
        ], $opts);
    }

    protected function callStripeCreatePaymentIntentWithMethod(int $amount, string $currency, string $customerId, string $paymentMethodId, array $metadata, array $opts = [])
    {
        return \Stripe\PaymentIntent::create([
            'amount' => $amount,
            'currency' => strtolower($currency),
            'customer' => $customerId,
            // ADR-962.53 — the PaymentIntent must allow the saved method's type : without it Stripe falls back to the
            // account's automatic methods (card…) and REFUSES every SEPA debit (« sepa_debit is not allowed »).
            'payment_method_types' => [static::methodTypeOf($paymentMethodId)],
            'payment_method' => $paymentMethodId,
            'confirm' => true,
            'off_session' => true,
            'metadata' => $metadata,
        ], $opts);
    }

    /**
     * ADR-962.55 — the bank's precise return code for a failed (SEPA) PaymentIntent : Stripe puts it on the charge
     * (failure_code, e.g. incorrect_account_holder_name, debit_not_authorized), the PaymentIntent error only says
     * « payment_intent_payment_attempt_failed / generic_decline ». Null when unknown or unreachable.
     */
    public function chargeFailureCode(string $paymentIntentId): ?string
    {
        try {
            $this->setApiKey();
            $pi = \Stripe\PaymentIntent::retrieve(['id' => $paymentIntentId, 'expand' => ['latest_charge']]);

            return $pi->latest_charge?->failure_code ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** ADR-962.58 — cancel a PaymentIntent the customer left open (no more confirmation possible). */
    public function cancelPaymentIntent(string $paymentIntentId): void
    {
        $this->setApiKey();
        $this->callStripeCancelPaymentIntent($paymentIntentId);
    }

    protected function callStripeCancelPaymentIntent(string $paymentIntentId)
    {
        return \Stripe\PaymentIntent::retrieve($paymentIntentId)->cancel(['cancellation_reason' => 'abandoned']);
    }

    /** ADR-962.53 — Stripe payment method type of a saved method (local profile ; card by default). */
    public static function methodTypeOf(string $paymentMethodId): string
    {
        $key = CompanyPaymentProfile::where('provider_key', 'stripe')->where('provider_payment_method_id', $paymentMethodId)->value('method_key');

        return $key === 'sepa_debit' ? 'sepa_debit' : 'card';
    }

    protected function callStripeCreateOnSessionPaymentIntent(int $amount, string $currency, string $customerId, array $metadata, array $opts = [], array $allowedMethods = ['card'])
    {
        return \Stripe\PaymentIntent::create([
            'amount' => $amount,
            'currency' => strtolower($currency),
            'customer' => $customerId,
            'payment_method_types' => $allowedMethods,
            'setup_future_usage' => 'off_session',
            'metadata' => $metadata,
        ], $opts);
    }

    protected function callStripeRefund(string $paymentIntentId, int $amount, array $metadata, array $opts = []): \Stripe\Refund
    {
        return \Stripe\Refund::create([
            'payment_intent' => $paymentIntentId,
            'amount' => $amount,
            'metadata' => $metadata,
        ], $opts);
    }

    protected function callStripeListPaymentIntents(string $customerId, int $sinceTimestamp): array
    {
        $all = [];
        $params = [
            'customer' => $customerId,
            'created' => ['gte' => $sinceTimestamp],
            'limit' => 100,
            'expand' => ['data.charges'],
        ];

        do {
            $response = \Stripe\PaymentIntent::all($params);
            $all = array_merge($all, $response->data);

            if ($response->has_more && count($response->data) > 0) {
                $params['starting_after'] = end($response->data)->id;
            }
        } while ($response->has_more);

        return $all;
    }

    protected function callStripeCreateSetupIntent(array $params, array $opts = [])
    {
        return \Stripe\SetupIntent::create($params, $opts);
    }

    protected function callStripeUpdateCustomer(string $customerId, array $params)
    {
        return \Stripe\Customer::update($customerId, $params);
    }

    protected function callStripeRetrievePaymentMethod(string $paymentMethodId)
    {
        return \Stripe\PaymentMethod::retrieve($paymentMethodId);
    }

    protected function callStripeDetachPaymentMethod(string $paymentMethodId)
    {
        return \Stripe\PaymentMethod::retrieve($paymentMethodId)->detach();
    }

    protected function callStripeRetrieveCheckoutSession(string $sessionId)
    {
        return \Stripe\Checkout\Session::retrieve($sessionId);
    }

    protected function callStripeRetrievePaymentIntent(string $paymentIntentId)
    {
        return \Stripe\PaymentIntent::retrieve($paymentIntentId);
    }

    protected function callStripeRetrieveSetupIntent(string $setupIntentId)
    {
        return \Stripe\SetupIntent::retrieve($setupIntentId);
    }

    protected function callStripeRetrieveDispute(string $disputeId)
    {
        return \Stripe\Dispute::retrieve($disputeId);
    }

    /**
     * ADR-971.9 — the provider's canonical dispute object (its balance transactions are full objects), for a reconciliation
     * the events alone cannot decide. Same run-time LIVE safeguard as every call (resolveSecretKey).
     */
    public function retrieveDispute(string $disputeId): array
    {
        $this->setApiKey();

        return $this->callStripeRetrieveDispute($disputeId)->toArray();
    }

    // ── Recovery helpers (ADR-228) ────────────────────────

    public function retrieveCheckoutSession(string $sessionId)
    {
        $this->setApiKey();

        return $this->callStripeRetrieveCheckoutSession($sessionId);
    }

    public function retrievePaymentIntent(string $paymentIntentId)
    {
        $this->setApiKey();

        return $this->callStripeRetrievePaymentIntent($paymentIntentId);
    }

    public function retrieveSetupIntent(string $setupIntentId)
    {
        $this->setApiKey();

        return $this->callStripeRetrieveSetupIntent($setupIntentId);
    }

    // ── Public helpers ───────────────────────────────────

    public function ensureStripeCustomer(Company $company): CompanyPaymentCustomer
    {
        $existing = CompanyPaymentCustomer::where('company_id', $company->id)
            ->where('provider_key', 'stripe')
            ->first();

        if ($existing) {
            return $existing;
        }

        // Lot 6b (H) — two simultaneous first calls create ONE Stripe customer (no orphan customer at the provider)
        $customer = $this->callStripeCreateCustomer($company, ['idempotency_key' => 'billing:customer:'.$company->id]);

        return CompanyPaymentCustomer::firstOrCreate(
            ['company_id' => $company->id, 'provider_key' => 'stripe'],
            ['provider_customer_id' => $customer->id],
        );
    }

    private static function rateLimitKey(?int $companyId = null): string
    {
        return $companyId ? "stripe-api:{$companyId}" : 'stripe-api:global';
    }

    private function enforceRateLimit(?int $companyId = null): void
    {
        $key = static::rateLimitKey($companyId);

        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT_MAX)) {
            throw new \RuntimeException('Stripe API rate limit exceeded.');
        }

        RateLimiter::hit($key, self::RATE_LIMIT_DECAY);
    }

    /**
     * Execute a Stripe API call with automatic retry on 429 (rate limit).
     * Exponential backoff: 1s, 2s, 4s.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private function callWithRetry(callable $fn, int $maxRetries = 3): mixed
    {
        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            try {
                return $fn();
            } catch (\Stripe\Exception\RateLimitException $e) {
                if ($attempt >= $maxRetries) {
                    Log::channel('billing')->error('[stripe] Rate limit exhausted after retries', [
                        'attempts' => $attempt + 1,
                        'error' => $e->getMessage(),
                    ]);

                    throw $e;
                }

                $delay = (int) (pow(2, $attempt) * 1_000_000); // 1s, 2s, 4s

                Log::channel('billing')->warning('[stripe] Rate limited (429), backing off', [
                    'attempt' => $attempt + 1,
                    'delay_seconds' => $delay / 1_000_000,
                ]);

                usleep($delay);
            }
        }

        // Unreachable but satisfies static analysis
        throw new \RuntimeException('callWithRetry: unreachable');
    }

    /**
     * Resolve Stripe secret key via module helpers → config fallback.
     */
    protected function resolveSecretKey(): ?string
    {
        $module = \App\Core\Billing\PlatformPaymentModule::where('provider_key', 'stripe')->first();
        $secret = $module?->getStripeSecretKey();
        $secret = $secret ?: (config('billing.stripe.secret') ?: null);

        // ADR-964.5 — LIVE safeguard AT RUN TIME (the save-time refusal does not cover a key from the server config or a
        // copy of the production database) : outside production a LIVE key is never used — no call, no real charge.
        if ($secret && ! app()->environment('production') && preg_match('/^(sk|rk)_live_/', $secret)) {
            \Illuminate\Support\Facades\Log::channel('billing')->critical('[stripe] LIVE secret key refused outside production — no provider call made');

            throw new \RuntimeException('Stripe LIVE key refused outside production.');
        }

        return $secret;
    }

    /**
     * Resolve Stripe publishable key via module helpers → config fallback.
     */
    /** Billing Lot 6b — the publishable key the Payment Element needs (public wrapper). */
    public function publishableKey(): ?string
    {
        return $this->resolvePublishableKey();
    }

    protected function resolvePublishableKey(): ?string
    {
        $module = \App\Core\Billing\PlatformPaymentModule::where('provider_key', 'stripe')->first();
        $pk = $module?->getStripePublishableKey();

        return $pk ?: (config('billing.stripe.key') ?: null);
    }

    private function setApiKey(): void
    {
        \Stripe\Stripe::setApiKey($this->resolveSecretKey());
    }

    /**
     * ADR-323: Build Stripe dashboard URLs for platform support tools.
     * Keeps provider URL knowledge inside the adapter — frontend stays agnostic.
     */
    public function getDashboardLinks(
        ?string $customerId = null,
        ?string $subscriptionId = null,
        ?string $invoiceId = null,
        ?string $paymentId = null,
    ): array {
        $base = 'https://dashboard.stripe.com';

        return [
            'customer_url' => $customerId ? "{$base}/customers/{$customerId}" : null,
            'subscription_url' => $subscriptionId ? "{$base}/subscriptions/{$subscriptionId}" : null,
            'invoice_url' => $invoiceId ? "{$base}/invoices/{$invoiceId}" : null,
            'payment_url' => $paymentId ? "{$base}/payments/{$paymentId}" : null,
        ];
    }
}
