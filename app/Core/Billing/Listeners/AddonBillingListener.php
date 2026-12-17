<?php

namespace App\Core\Billing\Listeners;

use App\Core\Billing\BillableEventService;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\CompanyEntitlements;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceAutoChargeService;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\InvoiceLineDescriptor;
use App\Core\Billing\PeriodBounds;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\ProrationCalculator;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Events\ModuleEnabled;
use App\Core\Models\Company;
use App\Core\Modules\PlatformModule;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Notifications\NotificationDispatcher;
use App\Notifications\Billing\AddonActivated;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-224: Creates addon subscription + invoice when a paid module is enabled.
 * ADR-328 S5: Trial guard — subscription tracked but no invoice during trial.
 * ADR-328 S1: Addon invoice = annexe of main subscription invoice when possible.
 *
 * Pipeline:
 *   1. Check if module has addon_pricing → skip if not
 *   2. Compute amount (flat/plan_flat pricing)
 *   3. Create/update CompanyAddonSubscription (inside transaction)
 *   4. ADR-328 S5: If trialing → stop here (first post-trial renewal includes addon lines)
 *   5. ADR-328 S1: If main invoice exists for current period → create annexe
 *      Otherwise create standalone invoice (pre-renewal case)
 *   6. If wallet doesn't cover it → invoice stays open for dunning
 */
class AddonBillingListener
{
    public function handle(ModuleEnabled $event): void
    {
        try {
            $this->process($event);
        } catch (\Throwable $e) {
            Log::error('[addon-billing] Failed to process addon billing', [
                'company_id' => $event->company->id,
                'module_key' => $event->moduleKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function process(ModuleEnabled $event): void
    {
        $company = $event->company;
        $moduleKey = $event->moduleKey;

        $pm = PlatformModule::where('key', $moduleKey)->first();

        if (! $pm || $pm->addon_pricing === null) {
            return;
        }

        $companyPlanKey = CompanyEntitlements::planKey($company);
        // BILL-SEAT-01 — tri-state price : an undetermined price is never read as free (P5 : last-resort guard — the
        // commercial authority refuses such an activation before the engine runs, so reaching this is an anomaly)
        $price = ModuleQuoteCalculator::price($pm, $companyPlanKey, $company);
        if (! $price->isDetermined()) {
            \App\Core\Billing\SeatBilling::alertUndetermined($company, $moduleKey, (string) $price->reason, 'activation');

            return;
        }
        $amount = (int) $price->monthlyCents;

        // a flat price of 0 is a free module (unchanged) ; a per-seat contract is recorded even at a legitimate zero
        if ($amount <= 0 && ! $price->isPerSeat()) {
            return;
        }

        $subscription = self::currentSubscription($company);

        $interval = self::intervalFor($subscription);

        // ADR-341: Grace period guard — if addon has future deactivated_at, just reactivate (clear deactivated_at)
        $existingAddon = CompanyAddonSubscription::where('company_id', $company->id)
            ->where('module_key', $moduleKey)
            ->first();

        if (self::inGracePeriod($existingAddon)) {
            $existingAddon->update(['deactivated_at' => null]);
            Log::channel('billing')->info('Addon reactivated during grace period — no new invoice', [
                'company_id' => $company->id,
                'module_key' => $moduleKey,
            ]);

            return;
        }

        // Phase 1: Create/update addon subscription (inside transaction)
        DB::transaction(function () use ($company, $moduleKey, $amount, $interval, $existingAddon, $price, $subscription) {
            $data = [
                'amount_cents' => $amount,
                'currency' => WalletLedger::ensureWallet($company)->currency,
                'interval' => $interval,
                'deactivated_at' => null,
            ] + \App\Core\Billing\SeatBilling::snapshot($price, $subscription); // BILL-SEAT-01 — contractual snapshot (Q9 : current tariff on a new activation)
            // round 2 (finding 4) : the snapshot's quantity is NOT billed yet — the mark stays where it was for this period (0
            // for a new one) until the activation is actually settled (markSettled), so a failed invoice is recounted, never free
            if (isset($data['billed_quantity'])) {
                $samePeriod = $existingAddon?->billed_period_start?->toDateString() === $data['billed_period_start'];
                $data['billed_quantity'] = $samePeriod ? (int) $existingAddon->billed_quantity : 0;
            }

            // ADR-341: Preserve original activated_at on reactivation
            if (! $existingAddon || $existingAddon->deactivated_at !== null) {
                $data['activated_at'] = now();
            }
            // Billing Lot 6b — explicit link to the spend intent that prepaid THIS activation (null otherwise)
            $data['spend_intent_id'] = self::$prepaidBy[$moduleKey] ?? null;

            CompanyAddonSubscription::updateOrCreate(
                ['company_id' => $company->id, 'module_key' => $moduleKey],
                $data,
            );
        });

        // BILL-SEAT-01 — a legitimate zero supplement : the contract is recorded, nothing is invoiced now
        if ($amount <= 0) {
            self::markSettled($company, $moduleKey, $price);

            return;
        }

        // ADR-328 S5: Trial guard — track addon but defer billing to first post-trial renewal
        if ($subscription && $subscription->isTrialing()) {
            Log::channel('billing')->info('Addon activated during trial — no invoice', [
                'company_id' => $company->id,
                'module_key' => $moduleKey,
                'amount' => $amount,
            ]);

            self::markSettled($company, $moduleKey, $price); // trial, first subscription invoice or spend intent : settled there

            return;
        }

        // ADR-962.89 : no current subscription yet (registration activates the chosen add-ons BEFORE it creates the
        // subscription) → track only. The first subscription invoice carries the add-on lines (PricingEngine / renewal) :
        // before, a trial company received standalone add-on invoices during its trial (DEV #5) and a paid registration
        // would have paid its add-ons twice.
        if (! $subscription) {
            Log::channel('billing')->info('Addon activated before any subscription — billed with the first subscription invoice', [
                'company_id' => $company->id,
                'module_key' => $moduleKey,
            ]);

            self::markSettled($company, $moduleKey, $price); // trial, first subscription invoice or spend intent : settled there

            return;
        }

        // Billing Lot 6b — the activation was settled BEFORE it ran (spend intent) : recorded, never invoiced again
        if (isset(self::$prepaidBy[$moduleKey])) {
            Log::channel('billing')->info('Addon activation prepaid by a spend intent — no new invoice', [
                'company_id' => $company->id, 'module_key' => $moduleKey, 'spend_intent_id' => self::$prepaidBy[$moduleKey],
            ]);

            self::markSettled($company, $moduleKey, $price); // trial, first subscription invoice or spend intent : settled there

            return;
        }

        // ADR-340: Idempotency guard — skip if addon already invoiced for current period
        $existingAddonInvoice = self::invoicedThisPeriod($company, $moduleKey);

        if ($existingAddonInvoice) {
            Log::channel('billing')->info('Addon already invoiced for current period — skipping', [
                'company_id' => $company->id,
                'module_key' => $moduleKey,
                'existing_invoice_id' => $existingAddonInvoice->id,
            ]);

            return;
        }

        // ── ADR-632 (M3) : routage V2 (consolidé) ────────────────────────────────────────────────
        // Deux gardes indépendantes : flag opérationnel (OFF par défaut) + éligibilité contractuelle.
        // Si routé V2 et traité → on enregistre un BillableEvent différé (prorata) et on NE crée NI
        // annexe NI facture (la Phase 2 V1 est sautée). Sinon → comportement V1 strictement inchangé.
        if ($this->shouldRouteV2($company, $subscription)
            && $this->tryRecordV2Activation($company, $subscription, $moduleKey, $amount)) {
            self::markSettled($company, $moduleKey, $price);

            return;
        }

        // Phase 2: Create addon invoice (outside transaction — InvoiceIssuer has its own)
        // ADR-328 S1: Prefer annexe of the current period's main invoice
        $moduleName = $pm->display_name_override ?? $pm->name;
        // ADR-952 — Platform settings read here. Add-ons follow the subscription's due date (« aligné sur l'abonnement ») :
        // the activation invoice covers today → end of the CURRENT period (the renewal then bills the add-on with the plan,
        // no overlap any more) ; its amount is prorated by days, or full when Platform « Prorata = aucun ».
        [$periodStart, $periodEnd, $unitAmount, $quantity, $metadata] = self::activationAmounts($subscription, $interval, $price);
        $amount = $unitAmount * $quantity;

        $mainInvoice = $subscription
            ? Invoice::where('subscription_id', $subscription->id)
                ->whereNull('parent_invoice_id')
                ->whereNotNull('finalized_at')
                ->where('period_start', '<=', now())
                ->where('period_end', '>=', now())
                ->latest('finalized_at')
                ->first()
            : null;

        // round 2 (finding 4) : the invoice and the per-seat mark it settles are written together, or not at all
        $invoice = DB::transaction(function () use ($mainInvoice, $company, $subscription, $periodStart, $periodEnd, $moduleName, $unitAmount, $quantity, $moduleKey, $metadata, $price) {
            $invoice = $mainInvoice
                ? InvoiceIssuer::createAnnexeDraft($mainInvoice, $company, $periodStart, $periodEnd)
                : InvoiceIssuer::createDraft($company, $subscription?->id, $periodStart, $periodEnd);

            $desc = InvoiceLineDescriptor::resolve($company->market?->locale ?? 'fr-FR');

            InvoiceIssuer::addLine(
                $invoice,
                'addon',
                $desc->addon($moduleName),
                $unitAmount,
                $quantity,
                moduleKey: $moduleKey,
                metadata: $metadata,
            );

            $invoice = InvoiceIssuer::finalize($invoice);
            self::markSettled($company, $moduleKey, $price);

            return $invoice;
        });

        // ADR-333: Auto-charge addon invoice (OUTSIDE transaction)
        // ADR-964.5 — a paid activation with NO payment method can only be a deferral authorised by Platform : nothing to
        // charge now — the invoice stays open until its due date (dunning collects it at term). Before, a bank-less
        // « collect » failed at once : invoice overdue a month early and « paiement échoué » sent to the customer.
        $method = \App\Core\Billing\CompanyPaymentProfile::where('company_id', $company->id)->where('is_default', true)->first();
        if ($method && \App\Core\Billing\PaymentGatewayManager::adapterFor($method->provider_key)) {
            // a refused card does not make it overdue early either : the activation was granted on payment terms (an
            // enable is only accepted deferred or wallet-settled) — recovery starts at the due date, never a suspension before
            InvoiceAutoChargeService::attempt($invoice, $subscription, recoveryOnRefusal: false);
        }

        Log::channel('billing')->info('Addon activation invoice created', [
            'company_id' => $company->id,
            'module_key' => $moduleKey,
            'amount' => $amount,
            'invoice_id' => $invoice->id,
        ]);

        // ADR-272: Notify company owner about addon activation
        try {
            $owner = $company->owner();

            if ($owner) {
                NotificationDispatcher::send(
                    topicKey: 'billing.addon_activated',
                    recipients: [$owner],
                    payload: ['module_name' => $moduleName, 'invoice_id' => $invoice->id, 'amount' => $invoice->formatted_total],
                    company: $company,
                    mailNotification: new AddonActivated($moduleName, $invoice),
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[addon-billing] Failed to send addon activation notification', [
                'company_id' => $company->id,
                'module_key' => $moduleKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * ADR-632 (M3) — deux gardes indépendantes. Le flag opérationnel est OFF par défaut : même une
     * company éligible reste V1 tant qu'il n'est pas activé (M4 doit pouvoir consommer les events).
     */
    private function shouldRouteV2($company, ?Subscription $subscription): bool
    {
        if (! config('billing.consolidated.route_activations', false)) {
            return false;
        }
        if (! $subscription || $subscription->v2_effective_at === null) {
            return false;
        }

        return ! $subscription->v2_effective_at->isFuture(); // date d'effet atteinte
    }

    /**
     * Enregistre l'activation mi-cycle comme BillableEvent différé (prorata). Retourne true si traité
     * en V2 ; false pour retomber sur V1 (facturation immédiate requise non encore supportée en V2, ou
     * période ambiguë → aucun prorata inventé).
     */
    private function tryRecordV2Activation($company, Subscription $subscription, string $moduleKey, int $amount): bool
    {
        // Facturation immédiate (politique contractuelle) : le chemin V2 immédiat n'existe pas (M5).
        // On NE transforme PAS silencieusement en différé → on maintient la politique existante (V1,
        // qui facture immédiatement) avec un diagnostic explicite.
        $billingMode = $subscription->metadata['billing_mode'] ?? 'deferred_next_invoice';
        if ($billingMode === 'immediate') {
            Log::channel('billing')->warning('[addon-billing][V2] facturation immédiate requise mais chemin V2 immédiat indisponible (M5) → maintien V1', [
                'company_id' => $company->id, 'module_key' => $moduleKey,
            ]);

            return false; // fallback V1
        }

        // Bornes de période semi-ouvertes ; anniversaire préservé ; ambigu → pas de prorata inventé.
        $pb = PeriodBounds::fromLegacy($subscription->current_period_start, $subscription->current_period_end);
        if (! $pb->isResolved()) {
            Log::channel('billing')->warning('[addon-billing][V2] période courante ambiguë → bascule V2 bloquée, maintien V1', [
                'company_id' => $company->id, 'module_key' => $moduleKey,
            ]);

            return false; // fallback V1 — aucun montant fictif
        }

        $addon = CompanyAddonSubscription::where('company_id', $company->id)->where('module_key', $moduleKey)->first();
        $activation = CarbonImmutable::now('UTC');
        $periodStart = CarbonImmutable::parse($subscription->current_period_start)->utc();
        $periodEnd = CarbonImmutable::parse($pb->endExclusive);

        // Activation après la fin de période (bord) → aucun prorata (sera facturé plein au prochain cycle).
        $changeDate = $activation->lt($periodStart) ? $periodStart : ($activation->gt($periodEnd) ? $periodEnd : $activation);
        $prorata = ProrationCalculator::compute(0, $amount, $periodStart, $periodEnd, $changeDate);

        // Identité stable de la transition : instance d'abonnement module + instant d'activation
        // (distingue activation/désactivation/réactivation ; rejeu = même clé = 1 seul event).
        $identity = sprintf('module_activation:%d:%s', $addon->id, optional($addon->activated_at)->timestamp ?? $activation->timestamp);

        app(BillableEventService::class)->record([
            'company_id' => $company->id,
            'subscription_id' => $subscription->id,
            'currency' => $addon->currency,
            'type' => 'module_activation',
            'module_key' => $moduleKey,
            'source_ref' => 'addon_sub:'.$addon->id,
            'service_date' => $activation,
            'service_period_start' => $changeDate,
            'service_period_end' => $periodEnd,
            'contractual_period_start' => $periodStart,
            'contractual_period_end' => $periodEnd,
            'price_snapshot_cents' => $amount,
            'proration_num' => $prorata['days_remaining'],
            'proration_den' => $prorata['total_days'],
            'amount_ht_cents' => $prorata['charge'],
            'commercial_policy_version' => $subscription->commercial_policy_version,
            'idempotency_key' => $identity,
        ]);

        Log::channel('billing')->info('[addon-billing][V2] activation mi-cycle → BillableEvent différé (aucune annexe/facture)', [
            'company_id' => $company->id, 'module_key' => $moduleKey,
            'prorata' => $prorata['days_remaining'].'/'.$prorata['total_days'], 'amount_ht' => $prorata['charge'],
        ]);

        return true;
    }

    /**
     * Billing Lot 6a — what activating this module WOULD invoice now (cents HT, 0 when no invoice would be issued),
     * computed by the very guards and period rule process() applies : no pricing / free, reactivation during the grace
     * period, trial, no subscription yet, already invoiced this period → 0 ; otherwise the aligned-period amount. The
     * deferred-payment gate reads THIS, never a separately rebuilt price (lesson of D6).
     */
    /**
     * Billing Lot 6b — module keys whose activation charge is ALREADY settled by a spend intent, set by
     * SpendIntentFulfiller for the duration of the activation : key => intent id. process() then records the add-on
     * WITHOUT invoicing it again (explicit link intent ↔ invoice ↔ activation ; invoicedThisPeriod stays a safety net).
     */
    public static array $prepaidBy = [];

    /** What activating the module invoices NOW (0 if nothing) — the canonical amount the decisions are taken on. */
    public static function pendingActivationCharge(Company $company, string $moduleKey): int
    {
        return self::activationLine($company, $moduleKey)['amount'] ?? 0;
    }

    /**
     * Billing Lot 6b — THE activation line of a paid module (the one process() invoices), or null when activating it
     * invoices nothing now (free, grace period, trial, no subscription yet, already invoiced for the period). Used by
     * the quote and the spend intent's draft invoice : what is accepted is what this listener would have invoiced.
     *
     * @return array{module_key: string, description: string, amount: int, monthly: int, period_start: string, period_end: string}|null
     */
    public static function activationLine(Company $company, string $moduleKey): ?array
    {
        $pm = PlatformModule::where('key', $moduleKey)->first();
        if (! $pm || $pm->addon_pricing === null) {
            return null;
        }
        // BILL-SEAT-01 (P4) — an undetermined price is refused (exception), never answered « nothing to invoice »
        $price = ModuleQuoteCalculator::price($pm, CompanyEntitlements::planKey($company), $company);
        $monthly = $price->monthlyOrFail($moduleKey);
        if ($monthly <= 0) {
            return null;
        }
        $existing = CompanyAddonSubscription::where('company_id', $company->id)->where('module_key', $moduleKey)->first();
        $subscription = self::currentSubscription($company);
        if (self::inGracePeriod($existing) || ! $subscription || $subscription->isTrialing() || self::invoicedThisPeriod($company, $moduleKey)) {
            return null;
        }
        [$start, $end, $unit, $quantity, $metadata] = self::activationAmounts($subscription, self::intervalFor($subscription), $price);
        $amount = $unit * $quantity;
        if ($amount <= 0) {
            return null;
        }

        return ['module_key' => $moduleKey, 'description' => InvoiceLineDescriptor::resolve($company->market?->locale ?? 'fr-FR')->addon($pm->display_name_override ?? $pm->name),
            'amount' => $amount, 'monthly' => $monthly, 'period_start' => $start, 'period_end' => $end,
            'unit_amount' => $unit, 'quantity' => $quantity, 'metadata' => $metadata, 'seat' => $price->seatTerms()];
    }

    /**
     * The activation line's amounts : a flat price is one line of the aligned-period amount ; a per-seat price is the
     * seats above the included units × the unit price of the period prorated to its end (rounded down per seat, the
     * ADR-952 rule), with the count as the readable proof (aggregates only).
     *
     * @return array{0: string, 1: string, 2: int, 3: int, 4: ?array} start, end, unit amount, quantity, metadata
     */
    private static function activationAmounts(?Subscription $subscription, string $interval, \App\Core\Modules\Pricing\ModulePrice $price): array
    {
        if (! $price->isPerSeat()) {
            [$start, $end, $amount] = self::alignedPeriod($subscription, $interval, (int) $price->monthlyCents);

            return [$start, $end, $amount, 1, null];
        }
        [$start, $end, $unit] = self::alignedPeriod($subscription, $interval, (int) $price->unitCents);

        return [$start, $end, $unit, $price->billableSeats(), \App\Core\Billing\SeatBilling::proof($price)];
    }

    private static function currentSubscription(Company $company): ?Subscription
    {
        return Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
    }

    private static function intervalFor(?Subscription $subscription): string
    {
        return $subscription?->interval ?? (PlatformBillingPolicy::instance()->default_billing_interval ?? 'monthly');
    }

    /** round 2 (finding 4) — the activation's seats are settled (invoiced, or billed elsewhere) : the per-seat mark moves */
    private static function markSettled(Company $company, string $moduleKey, \App\Core\Modules\Pricing\ModulePrice $price): void
    {
        if (! $price->isPerSeat() || ! $price->isDetermined()) {
            return;
        }
        $row = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->where('module_key', $moduleKey)->first();
        // never below what this period already billed (a lower mark would bill those seats a second time)
        $row?->update(['billed_quantity' => max((int) $row->billed_quantity, (int) $price->quantity)]);
    }

    private static function inGracePeriod(?CompanyAddonSubscription $addon): bool
    {
        return $addon && $addon->deactivated_at && $addon->deactivated_at->gt(now());
    }

    private static function invoicedThisPeriod(Company $company, string $moduleKey): ?Invoice
    {
        return Invoice::whereHas('lines', fn ($q) => $q->where('module_key', $moduleKey))
            ->where('company_id', $company->id)
            ->where('period_start', '<=', now())
            ->where('period_end', '>=', now())
            ->whereNotIn('status', ['void', 'draft']) // a draft (an open spend intent's quote) is not an invoice yet
            ->first();
    }

    /**
     * ADR-952 — the activation invoice of an add-on : today → end of the CURRENT subscription period. The add-on price is
     * MONTHLY ; a period's price is monthly × months of the subscription interval (12 for yearly — before, a yearly
     * subscription got one month for twelve). Prorated by days unless Platform « Prorata = aucun ».
     *
     * @return array{0: string, 1: string, 2: int} period start, period end, amount (cents HT)
     */
    public static function alignedPeriod(?Subscription $subscription, string $interval, int $monthlyAmount, ?\Carbon\CarbonImmutable $from = null): array
    {
        $periodPrice = self::periodPrice($monthlyAmount, $interval);
        $today = ($from ?? \Carbon\CarbonImmutable::now())->startOfDay(); // BILL-SEAT-01 : a settlement prorates from the cancellation day
        $end = $subscription?->current_period_end ? \Carbon\CarbonImmutable::instance($subscription->current_period_end)->startOfDay() : null;
        $start = $subscription?->current_period_start ? \Carbon\CarbonImmutable::instance($subscription->current_period_start)->startOfDay() : null;
        if ($end === null || $start === null || $end->lte($today) || $end->lte($start)) {
            // no current period known : one full period from today (never an invented prorata)
            return [$today->toDateString(), ($interval === 'yearly' ? $today->addYear() : $today->addMonth())->toDateString(), $periodPrice];
        }
        $from = $today->lt($start) ? $start : $today; // a period not started yet is billed in full
        $charged = PlatformBillingPolicy::instance()->prorates()
            ? ProrationCalculator::compute(0, $periodPrice, $start, $end, $from)['charge']
            : $periodPrice;

        return [$from->toDateString(), $end->toDateString(), $charged];
    }

    /** ADR-952 — price of one subscription period for a MONTHLY add-on price */
    public static function periodPrice(int $monthlyAmount, ?string $interval): int
    {
        return $interval === 'yearly' ? $monthlyAmount * 12 : $monthlyAmount;
    }
}
