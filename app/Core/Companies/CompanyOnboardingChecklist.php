<?php

namespace App\Core\Companies;

use App\Company\Security\MembershipInvitation;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\Subscription;
use App\Core\Documents\CompanyDocument;
use App\Core\Documents\MemberDocument;
use App\Core\Fields\CompanyCreationFields;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Modules\CompanyModule;

/**
 * ADR-383 / ADR-834 — the ONE computation of a company's start-up state.
 *  - ownerSteps()  : the getting-started checklist shown to the owner (unchanged ADR-383 semantics) ;
 *  - forPlatform() : what Platform needs to bring a company it created into service — the owner's steps plus
 *    the set-up items only Platform can see (administrator activation, required identity fields, subscription
 *    state, initial decisions left to the company). « Created » is never reported as « in service ».
 */
final class CompanyOnboardingChecklist
{
    /**
     * ADR-962.7 (H2) — the owner's ONE start-up list, ending on real work : the company's details, its convention when
     * it applies, the online payment method when the provider takes cards, then the FIRST USE of each active module as
     * the module declares it (manifest `setup['first_use']` : « your first person », « your first shipment »…). Gone :
     * « account created » (always done, it only padded the progress) and « activate a module » (it pushed to buy ;
     * the useful modules are prepared at sign-up, ADR-566). « Invite a member » and « first document » remain only for
     * a company whose modules declare no first use.
     *
     * @return list<array{key: string, completed: bool, to?: array}>
     */
    public static function ownerSteps(Company $company): array
    {
        $steps = [
            ['key' => 'company_profile', 'completed' => FieldValue::where('model_type', $company->getMorphClass())
                ->where('model_id', $company->id)
                ->whereHas('definition', fn ($q) => $q->where('scope', FieldDefinition::SCOPE_COMPANY))
                ->whereNotNull('value')
                ->exists()],
        ];
        // The « payment method » step only applies when the provider can register a card online (Stripe) —
        // with provider null/internal it is impossible, so it is excluded instead of blocking the checklist.
        // ADR-962.7 — and only when something is actually charged : a free plan is never asked for a card
        $current = Subscription::where('company_id', $company->id)->where('is_current', true)->first(['provider', 'plan_price_cents']);
        if ($current?->provider === 'stripe' && (int) $current->plan_price_cents > 0) {
            $steps[] = ['key' => 'payment_method', 'completed' => CompanyPaymentProfile::where('company_id', $company->id)->exists()];
        }
        array_push($steps, ...self::conventionSteps($company)); // ADR-918 (O6)

        $firstUses = self::firstUseSteps($company);
        if ($firstUses === []) {
            $steps[] = ['key' => 'invite_member', 'completed' => $company->memberships()->count() > 1];
            $steps[] = ['key' => 'first_document', 'completed' => CompanyDocument::where('company_id', $company->id)->exists()
                || MemberDocument::where('company_id', $company->id)->exists()];
        }

        return [...$steps, ...$firstUses];
    }

    /** ADR-962.7 — first use declared by each ACTIVE module, in the modules' order ; the Core never names a trade. */
    private static function firstUseSteps(Company $company): array
    {
        $out = [];
        // people before the operations they carry out (the driver exists before the first shipment is assigned)
        $defs = collect(\App\Core\Modules\ModuleRegistry::definitions())
            ->sortBy(fn ($m) => [$m->surface === 'operations' ? 1 : 0, $m->sortOrder]);
        foreach ($defs as $key => $manifest) {
            $class = $manifest->setup['first_use'] ?? null;
            if (! $class || ! \App\Core\Modules\ModuleGate::isActive($company, $key)) {
                continue;
            }
            /** @var \App\Core\Modules\Setup\ModuleFirstUse $use */
            $use = app($class);
            $out[] = ['key' => $use->key(), 'completed' => $use->done($company), 'to' => $use->to()];
        }

        return $out;
    }

    /**
     * ADR-918 (O6) — what the convention still needs, shown only when it applies : confirm the convention (HR module
     * active), choose the sub-sector (only if validated provisions depend on it), assign the conventions the other
     * establishments declare. Cheap reads only.
     *
     * @return list<array{key: string, completed: bool}>
     */
    private static function conventionSteps(Company $company): array
    {
        if (! \App\Core\Modules\ModuleGate::isActive($company, 'workforce') || ! \Illuminate\Support\Facades\Schema::hasColumn('companies', 'convention_scope')) {
            return [];
        }
        $steps = [['key' => 'confirm_convention', 'completed' => $company->convention_confirmed_at !== null]];
        $cc = $company->default_convention_collective_id;
        if ($cc && \App\Core\Workforce\ConventionCollectiveRule::query()->where('convention_collective_id', $cc)->whereNotNull('annex')->get()->contains(fn ($r) => $r->isApplicable())) {
            $steps[] = ['key' => 'convention_scope', 'completed' => (bool) $company->convention_scope];
        }
        $declared = (array) (\App\Modules\Workforce\Conventions\CompanyConventionEvidence::query()->where('company_id', $company->id)->value('declared_idcc') ?? []);
        $others = collect($declared)->map(fn ($i) => \App\Modules\Workforce\Conventions\ConventionCatalogue::find((string) $i, (string) $company->market_key)?->id)
            ->filter()->reject(fn ($id) => $id === (int) $cc)->values();
        if ($others->isNotEmpty()) {
            $assigned = \App\Core\Workforce\Establishment::withoutGlobalScopes()->where('company_id', $company->id)->whereNull('archived_at')->pluck('convention_collective_id')->map(fn ($i) => (int) $i)->all();
            $steps[] = ['key' => 'establishment_conventions', 'completed' => $others->every(fn ($id) => in_array($id, $assigned, true))];
        }

        return $steps;
    }

    /**
     * @return array{in_service: bool, items: list<array{key: string, status: string, detail: array}>, owner_steps: list<array{key: string, completed: bool}>, completed_count: int, total_count: int}
     */
    public static function forPlatform(Company $company, ?array $initialization = null): array
    {
        $items = [self::administratorItem($company), self::requiredFieldsItem($company), self::subscriptionItem($company)];
        $pending = array_values(array_filter(array_map(
            fn ($kind, $p) => ($p['skipped'] ?? null) === 'explicit_decision_not_taken' ? $kind : null,
            array_keys($initialization['presets'] ?? []),
            $initialization['presets'] ?? [],
        )));
        $items[] = ['key' => 'initial_decisions', 'status' => $pending === [] ? 'done' : 'todo', 'detail' => ['pending' => $pending, 'path' => $initialization['path'] ?? null]];

        $blocking = array_filter($items, fn ($i) => in_array($i['key'], ['administrator', 'required_fields', 'subscription'], true) && $i['status'] !== 'done');

        $result = [
            'in_service' => $blocking === [],
            'items' => $items,
            'owner_steps' => self::ownerSteps($company),
            'completed_count' => count(array_filter($items, fn ($i) => $i['status'] === 'done')),
            'total_count' => count($items),
        ];

        return $result + ['stage' => self::stage($result)];
    }

    /**
     * The single start-of-service stage shown to Platform, from the checklist :
     * created → administrator_invited → awaiting_payment → operational. Never « operational » while the
     * administrator has not activated, a required field is missing or the subscription is not usable.
     */
    public static function stage(array $onboarding): string
    {
        if ($onboarding['in_service']) {
            return 'operational';
        }
        $items = collect($onboarding['items'])->keyBy('key');
        $admin = $items->get('administrator');
        if ($admin && $admin['status'] !== 'done') {
            return in_array($admin['detail']['state'] ?? null, ['awaiting_activation', 'awaiting_acceptance'], true) ? 'administrator_invited' : 'created';
        }
        if (($items->get('subscription')['detail']['status'] ?? null) === 'pending_payment') {
            return 'awaiting_payment';
        }

        return 'created';
    }

    private static function administratorItem(Company $company): array
    {
        $owner = Membership::where('company_id', $company->id)->where('role', 'owner')->with('user:id,first_name,last_name,email,password_set_at')->oldest('id')->first();
        if (! $owner) {
            return ['key' => 'administrator', 'status' => 'todo', 'detail' => ['state' => 'missing']];
        }
        $invitation = MembershipInvitation::summary($owner);
        $state = match (true) {
            $owner->isPendingAcceptance() => MembershipInvitation::isExpired($owner) ? 'expired' : 'awaiting_acceptance',
            ! $owner->user?->password_set_at => ($invitation['delivery'] ?? null) === MembershipInvitation::DELIVERY_FAILED ? 'delivery_failed' : 'awaiting_activation',
            default => 'active',
        };

        return ['key' => 'administrator', 'status' => $state === 'active' ? 'done' : 'todo', 'detail' => [
            'state' => $state,
            'membership_id' => $owner->id,
            'name' => trim(($owner->user?->first_name ?? '').' '.($owner->user?->last_name ?? '')),
            'email' => $owner->user?->email,
            'invitation' => $invitation,
        ]];
    }

    private static function requiredFieldsItem(Company $company): array
    {
        $required = collect(CompanyCreationFields::resolve((string) $company->jobdomain_key, $company->market_key, app()->getLocale()))->where('required', true);
        $filled = FieldValue::where('model_type', $company->getMorphClass())->where('model_id', $company->id)->whereNotNull('value')
            ->whereHas('definition', fn ($q) => $q->where('scope', FieldDefinition::SCOPE_COMPANY)->whereIn('code', $required->pluck('code')))
            ->with('definition:id,code')->get()->filter(fn ($v) => trim((string) json_encode($v->value), '"') !== '')
            ->pluck('definition.code')->all();
        $missing = $required->reject(fn ($f) => in_array($f['code'], $filled, true))->values();

        return ['key' => 'required_fields', 'status' => $missing->isEmpty() ? 'done' : 'todo', 'detail' => [
            'missing' => $missing->map(fn ($f) => ['code' => $f['code'], 'label' => $f['label']])->all(),
            'legal_status_set' => $company->legal_status_key !== null,
        ]];
    }

    private static function subscriptionItem(Company $company): array
    {
        $sub = Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
        $status = $sub?->status;

        return ['key' => 'subscription', 'status' => in_array($status, ['active', 'trialing'], true) ? 'done' : 'todo', 'detail' => [
            'status' => $status ?? 'none',
            'plan_key' => $sub?->plan_key ?? $company->plan_key,
            'trial_ends_at' => $sub?->trial_ends_at?->toIso8601String(),
            'current_period_end' => $sub?->current_period_end?->toIso8601String(),
        ]];
    }
}
