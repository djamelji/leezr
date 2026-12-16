<?php

namespace App\Modules\Infrastructure\Auth\UseCases;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\BillingCoupon;
use App\Core\Billing\PaymentGatewayManager;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Companies\CompanyProvisioner;
use App\Core\Fields\CompanyCreationFields;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\SignupOffer;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Plans\Plan;
use App\Core\Registration\RegistrationFunnelEvent;
use App\Modules\Core\Billing\Services\CouponService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegisterCompanyUseCase
{
    public function __construct(
        private readonly PaymentGatewayManager $gateway,
    ) {}

    /** @return array<string, string> the values, with the billing e-mail defaulted to the account's */
    private function requireBillingIdentity(array $values, bool $sameAsCompany, string $accountEmail): array
    {
        $values['billing_email'] = trim((string) ($values['billing_email'] ?? '')) ?: $accountEmail;
        $errors = [];
        foreach (\App\Core\Billing\BillingIdentity::FIELDS as $code) {
            $source = $sameAsCompany && $code !== 'billing_email' ? str_replace('billing_', 'company_', $code) : $code;
            if (trim((string) ($values[$source] ?? $values[$code] ?? '')) === '') {
                $errors["dynamic_fields.$source"] = [__('billing.registration_identity_required')];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }

    public function execute(RegisterCompanyData $data): RegisterCompanyResult
    {
        $planKey = $data->planKey ?? 'starter';
        $plan = Plan::where('key', $planKey)->first();
        $isFree = ! $plan || ($plan->price_monthly <= 0 && $plan->price_yearly <= 0);
        $interval = $data->billingInterval ?? 'monthly';

        // ADR-835 : company fields checked by the SAME rule as the Platform creation wizard (required, formats,
        // defaults, JobDomain customisation) — before anything is created.
        $checkedFields = CompanyCreationFields::validate($data->jobdomainKey, CompanyProvisioner::resolveMarketKey($data->marketKey), $data->dynamicFields, app()->getLocale());
        if ($checkedFields['errors'] !== []) {
            throw ValidationException::withMessages(collect($checkedFields['errors'])->mapWithKeys(fn ($m, $code) => ["dynamic_fields.$code" => [$m]])->all());
        }

        // Anti-abuse: check if this email already used a trial (any previous company)
        $hasUsedTrial = false;
        $existingUser = User::where('email', $data->email)->first();
        if ($existingUser) {
            $companyIds = $existingUser->companies()->pluck('companies.id');
            $hasUsedTrial = $companyIds->isNotEmpty() && Subscription::whereIn('company_id', $companyIds)
                ->whereNotNull('trial_ends_at')
                ->exists();
        }

        $hasTrial = ! $hasUsedTrial && ($plan?->trial_days ?? 0) > 0;

        // ADR-964.1 — a paid plan WITHOUT trial is paid today : its billing identity (BillingIdentity::FIELDS, the absolute
        // block of every paid operation) is required HERE, before anything is created — never discovered at the payment
        // step. The billing e-mail defaults to the account's (modifiable on the screen). With a trial it stays optional
        // (asked before the end of the trial). Generic fields : no market-specific rule.
        if (! $isFree && ! $hasTrial) {
            $checkedFields['values'] = $this->requireBillingIdentity($checkedFields['values'], $data->billingSameAsCompany, $data->email);
        }

        // ADR-851 : a promotional code is checked BEFORE anything is created, by the SAME engine as the public preview
        // and the company side (CouponService::validate : active, period, usage limits, plan, billing cycle, first
        // purchase — a company being created has no usage and no subscription yet). An invalid code is refused
        // explicitly (422, with its reason) : never silently dropped.
        $preCoupon = null;
        if ($data->couponCode) {
            $check = app(CouponService::class)->validate($data->couponCode, new \App\Core\Models\Company, $planKey, $interval);
            if (! $check['valid']) {
                throw ValidationException::withMessages(['coupon_code' => [__('coupon.'.$check['error'])]]);
            }
            $preCoupon = $check['coupon'];
        }

        // MF-3A (R-004, R-047) — every check BEFORE anything is created : the options must be offered by the commercial
        // authority (with their paid requirements chosen), and a paid signup must carry the fingerprint of the very terms
        // the summary showed (plan, cycle, options, requirements, amounts, tax, coupon) — different terms are refused, never
        // billed. A free signup (nothing billed) needs no financial confirmation.
        $marketKey = CompanyProvisioner::resolveMarketKey($data->marketKey);
        if ($data->addonKeys !== [] && ($refusal = SignupOffer::refusal($data->jobdomainKey, $planKey, $data->addonKeys, $marketKey)) !== null) {
            throw ValidationException::withMessages(['addon_keys' => [SignupOffer::refusalMessage($refusal)]]);
        }
        $quote = $plan ? SignupOffer::quote($data->jobdomainKey, $planKey, $interval, (string) $marketKey, $data->addonKeys, $preCoupon) : null;
        if ($quote && $quote['breakdown']->total > 0 && ! hash_equals($quote['hash'], (string) $data->quoteHash)) {
            throw ValidationException::withMessages(['quote_hash' => [__($data->quoteHash ? 'modules.signup.quote_changed' : 'modules.signup.quote_required')]]);
        }

        $result = DB::transaction(function () use ($data, $checkedFields, $planKey, $plan, $isFree, $hasTrial, $interval, $preCoupon) {
            $user = User::create([
                'first_name' => $data->firstName,
                'last_name' => $data->lastName,
                'email' => $data->email,
                'password' => $data->password,
                'password_set_at' => now(),
            ]);

            // ADR-834 : shared creation engine (identity, single activity, initial configuration, fields).
            $company = CompanyProvisioner::create($data->companyName, CompanyProvisioner::resolveMarketKey($data->marketKey), $data->jobdomainKey, $planKey);

            $company->memberships()->create([
                'user_id' => $user->id,
                'role' => 'owner',
            ]);

            CompanyProvisioner::initializeActivity($company, $data->jobdomainKey, $user->id);
            CompanyProvisioner::applyIdentity($company, $data->legalStatusKey, $checkedFields['values'], $data->billingSameAsCompany);

            // ADR-300: Activate selected addon modules at registration
            // MF-3A — a refusal is never silent : it cancels the whole registration (nothing created, nothing billed)
            foreach ($data->addonKeys as $addonKey) {
                $enabled = ModuleActivationEngine::enable($company, $addonKey);
                if (! $enabled['success']) {
                    throw ValidationException::withMessages(['addon_keys' => [__('modules.signup.activation_refused', [
                        'module' => ModuleActivationEngine::label($addonKey), 'reason' => $enabled['data']['message'] ?? '']),
                    ]]);
                }
            }
            // COM-FIX-01 : the modules the profile grants without a sale that the chosen add-ons now cover (e.g. Incidents over Workforce)
            \App\Core\Modules\ProfileGrantedModules::activateAtCreation($company);

            // ADR-918 : the confirmed convention and its presets, AFTER the modules the client chose (same step as the
            // Platform creation) — no module activated here
            \App\Modules\Workforce\Conventions\CompanyConventionSetup::atCreation($company, $data->conventionId, $data->conventionConfirmed, $data->conventionScope, $user->id);

            // ADR-231: Create subscription at registration
            if ($isFree) {
                $freePeriodEnd = $interval === 'yearly'
                    ? now()->addYear()
                    : now()->addMonth();

                Subscription::create([
                    'company_id' => $company->id,
                    'plan_key' => $planKey,
                    'interval' => $interval,
                    'status' => 'active',
                    'provider' => 'internal',
                    'is_current' => 1,
                    'current_period_start' => now(),
                    'current_period_end' => $freePeriodEnd,
                ]);
            } elseif ($hasTrial) {
                $trialSub = Subscription::create([
                    'company_id' => $company->id,
                    'plan_key' => $planKey,
                    'interval' => $interval,
                    'status' => 'trialing',
                    'provider' => 'internal',
                    'is_current' => 1,
                    'current_period_start' => now(),
                    'current_period_end' => now()->addDays($plan->trial_days),
                    'trial_ends_at' => now()->addDays($plan->trial_days),
                ]);

                // ADR-286: Notify owner that trial has started
                NotificationDispatcher::send(
                    topicKey: 'billing.trial_started',
                    recipients: [$user],
                    payload: [
                        'plan_name' => $planKey,
                        'trial_days' => $plan->trial_days,
                        'trial_ends_at' => $trialSub->trial_ends_at->toDateString(),
                    ],
                    company: $company,
                    mailNotification: new \App\Notifications\Billing\TrialStarted($trialSub),
                );
            }
            // Paid no-trial: subscription created by createCheckout() after transaction

            // ADR-320 / ADR-851 : attach the PRE-VALIDATED coupon (re-checked under a row lock : the last remaining use of
            // a limited code cannot be taken twice) — re-validating here failed « first purchase » codes, since the
            // subscription had just been created.
            if ($preCoupon) {
                $locked = BillingCoupon::whereKey($preCoupon->id)->lockForUpdate()->first();
                if (! $locked || ! $locked->isUsable()) {
                    throw ValidationException::withMessages(['coupon_code' => [__('coupon.coupon_exhausted')]]);
                }
                $sub = Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
                if ($sub) {
                    $sub->update([
                        'coupon_id' => $locked->id,
                        'coupon_months_remaining' => $locked->duration_months === 0 ? null : ($locked->duration_months ?? 1),
                    ]);
                }
            }

            return new RegisterCompanyResult($user, $company);
        });

        // ADR-918 : the conventions the company declares (official directory, cached by the signup lookup) — outside the
        // transaction, best effort : an unreachable directory never blocks a registration
        try {
            \App\Modules\Workforce\Conventions\CompanyConventionEvidence::refreshFor($result->company, app(\App\Modules\Workforce\Conventions\Sources\CompanyRegistry::class));
        } catch (\Throwable) {
        }

        // After transaction: paid plan → collect payment method
        // ADR-303: trial_requires_payment_method governs whether we ask for PM during trial
        $checkout = null;
        $checkoutPending = false;
        if (! $isFree) {
            $policy = PlatformBillingPolicy::instance();
            $skipCheckout = $hasTrial && ! $policy->trial_requires_payment_method;

            // ADR-964.1 — a free trial is never charged before its end (the « immediate » trial charge was retired) : the
            // first invoice is the canonical renewal at the end of the trial

            // MF-3A — the account and the company are committed : a provider failure here must not leave a half-answered
            // registration (500, not signed in). Nothing was charged ; the checkout is idempotent (ADR-962.89, Stripe
            // idempotency key), so the company resumes it from its billing page (POST /billing/checkout) without double billing.
            if (! $skipCheckout) {
                try {
                    $checkout = $this->gateway->driver()->createCheckout(
                        $result->company,
                        $planKey,
                        $interval,
                    );
                } catch (\Throwable $e) {
                    $checkoutPending = true;
                    \Illuminate\Support\Facades\Log::channel('billing')->error('Registration checkout failed — resumable from billing', [
                        'company_id' => $result->company->id, 'error' => $e->getMessage()]);
                    // MF-6 (checkout_pending) — the terms chosen (plan, cycle) are kept as the engine's own pending
                    // subscription, exactly what the provider's checkout creates first : Billing shows the offer awaiting
                    // payment and resumes it (subscription settlement / FirstPeriodSettlement reuse this row under the spend
                    // lock : never a second subscription, never a second charge). Nothing is charged here.
                    $this->keepChosenTerms($result->company, $planKey, $interval);
                }
            }

            // ADR-320 / ADR-851 : createCheckout may create a NEW current subscription (paid plan without trial, or a trial
            // that requires a payment method) : the pre-validated coupon is attached to the CURRENT subscription — before,
            // it stayed on the superseded one and was lost. Never re-validated against the company just created.
            if ($preCoupon) {
                $sub = Subscription::where('company_id', $result->company->id)->where('is_current', 1)->first();
                if ($sub && ! $sub->coupon_id) {
                    $sub->update([
                        'coupon_id' => $preCoupon->id,
                        'coupon_months_remaining' => $preCoupon->duration_months === 0 ? null : ($preCoupon->duration_months ?? 1),
                    ]);
                }
            }
        }

        // Track funnel completion (P3-1: Onboarding Funnel)
        try {
            // ADR-849 : keyed by the journey id when the screen sent one (one `completed` per journey) ;
            // a registration without journey id (API) still counts as completed, keyed by its session.
            $journey = $data->funnelId ?? session()->getId();
            RegistrationFunnelEvent::firstOrCreate(
                ['funnel_id' => $data->funnelId, 'step' => RegistrationFunnelEvent::COMPLETED, 'session_id' => $journey],
                ['company_id' => $result->company->id],
            );
        } catch (\Throwable) {
            // Non-critical — never block registration
        }

        // Audit outside transaction — non-critical side-effect
        app(AuditLogger::class)->logCompany(
            $result->company->id,
            AuditAction::REGISTER,
            'user',
            (string) $result->user->id,
            ['actorId' => $result->user->id, 'metadata' => ['email' => $result->user->email]],
        );

        return new RegisterCompanyResult($result->user, $result->company, $checkout, $checkoutPending);
    }

    /** The pending subscription the provider's checkout would have created (same shape as StripePaymentAdapter). */
    private function keepChosenTerms(\App\Core\Models\Company $company, string $planKey, string $interval): void
    {
        DB::transaction(function () use ($company, $planKey, $interval) {
            $pending = Subscription::where('company_id', $company->id)->where('is_current', 1)->where('status', 'pending_payment')
                ->where('plan_key', $planKey)->where('interval', $interval)->lockForUpdate()->first();
            // a free period or a trial already running for these terms is the company's offer : the provider only had to
            // collect a payment method, resumable from Billing — never replaced by a payment demand
            $running = Subscription::where('company_id', $company->id)->where('is_current', 1)
                ->whereIn('status', ['trialing', 'active'])->exists();
            if ($pending || $running) {
                return;
            }
            Subscription::supersedeCurrent($company->id);
            Subscription::create([
                'company_id' => $company->id,
                'plan_key' => $planKey,
                'interval' => $interval,
                'status' => 'pending_payment',
                'provider' => $this->gateway->getDefaultDriver(),
                'is_current' => 1,
                'current_period_start' => now(),
                'current_period_end' => $interval === 'yearly' ? now()->addYear() : now()->addMonth(),
            ]);
        });
    }
}
