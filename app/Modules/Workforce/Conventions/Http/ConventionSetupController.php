<?php

namespace App\Modules\Workforce\Conventions\Http;

use App\Http\Controllers\Controller;
use App\Core\Workforce\Establishment;
use App\Modules\Workforce\Conventions\CompanyConfigurationResolver;
use App\Modules\Workforce\Conventions\CompanyConventionEvidence;
use App\Modules\Workforce\Conventions\CompanyConventionSetup;
use App\Modules\Workforce\Conventions\ConventionCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-918 (O3, O6, O8) — the company's convention situation : its confirmed convention and sub-sector, the conventions
 * its establishments declare and those already assigned, what stays to verify. Setting the sub-sector (or asking to
 * align on the convention) only PROPOSES the missing functions / absence types : the company accepts them one by one.
 */
class ConventionSetupController extends Controller
{
    public function show(Request $request, CompanyConfigurationResolver $resolver): JsonResponse
    {
        $company = $request->attributes->get('company');
        if ($request->filled('convention_id')) { // an establishment's own convention : its sub-sectors only
            $other = $resolver->resolve(['company' => $company, 'convention_id' => (int) $request->query('convention_id'), 'scope' => null]);

            return response()->json(['scope_options' => collect($other['scopes'])->where('validated', true)->map(fn ($s) => ['slug' => $s['slug'], 'label' => $s['label']])->values()->all()]);
        }
        $c = $company->default_convention_collective_id ? $resolver->resolve(['company' => $company]) : null;
        $evidence = CompanyConventionEvidence::query()->where('company_id', $company->id)->first();
        $declared = collect((array) ($evidence?->declared_idcc ?? []))->map(fn ($i) => ConventionCatalogue::find((string) $i, (string) $company->market_key))->filter();
        $assigned = Establishment::withoutGlobalScopes()->where('company_id', $company->id)->whereNull('archived_at')->whereNotNull('convention_collective_id')->pluck('convention_collective_id')->map(fn ($i) => (int) $i)->all();

        return response()->json([
            'confirmed' => $company->convention_confirmed_at !== null,
            'convention' => $company->defaultConventionCollective ? ['id' => $company->default_convention_collective_id, 'name' => $company->defaultConventionCollective->short_name] : null,
            'scope' => $company->convention_scope,
            'scope_options' => collect($c['scopes'] ?? [])->where('validated', true)->map(fn ($s) => ['slug' => $s['slug'], 'label' => $s['label']])->values()->all(),
            'to_verify' => count($c['blocked'] ?? []),
            // ADR-924 : whether the agreement is really followed automatically here (no internals exposed to the company)
            'automatic' => \App\Modules\Workforce\Conventions\ConventionAutomationStatus::for((string) ($company->market_key ?: 'FR'))['automatic'],
            // conventions declared by the company's establishments, other than its own, and whether an establishment carries them
            'establishment_conventions' => $declared->reject(fn ($cc) => $cc->id === (int) $company->default_convention_collective_id)
                ->map(fn ($cc) => ['id' => $cc->id, 'name' => $cc->short_name, 'assigned' => in_array($cc->id, $assigned, true)])->values()->all(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['convention_scope' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/']]);
        $company = $request->attributes->get('company');
        abort_if($company->convention_confirmed_at === null || ! $company->default_convention_collective_id, 422, __('conventions.setup.confirm_first'));

        return response()->json(CompanyConventionSetup::forExisting($company, (int) $company->default_convention_collective_id, $data['convention_scope'] ?? null, $request->user()?->id));
    }

    public function align(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        abort_if($company->convention_confirmed_at === null || ! $company->default_convention_collective_id, 422, __('conventions.setup.confirm_first'));

        return response()->json(CompanyConventionSetup::forExisting($company, (int) $company->default_convention_collective_id, $company->convention_scope, $request->user()?->id));
    }

    /** ADR-921 — each rule with its source, provenance, version, date and scope (per establishment / category on request) */
    public function rules(Request $request, \App\Modules\Workforce\Conventions\CompanyRuleSources $sources): JsonResponse
    {
        $d = $request->validate(['establishment_id' => ['nullable', 'integer'], 'category' => ['nullable', 'string', 'max:60'], 'date' => ['nullable', 'date']]);

        return response()->json($sources->list($request->attributes->get('company'), $d['establishment_id'] ?? null, $d['category'] ?? null, $d['date'] ?? null));
    }

    /** ADR-921 — « Revenir à la valeur recommandée » : the own setting ends today, the referential applies again */
    public function revert(Request $request, string $key, \App\Modules\Workforce\Conventions\CompanyRuleSources $sources): JsonResponse
    {
        return response()->json($sources->revert($request->attributes->get('company'), $key, $request->user()?->id));
    }

    /** ADR-922 — the company's compliance configuration (inherited from its confirmed convention), per category / establishment */
    /** ADR-931 — « Votre configuration » : the resolved parameters with the company's own settings on the same rows */
    public function compliance(Request $request, \App\Modules\Workforce\Conventions\CompanyConfiguration $configuration): JsonResponse
    {
        $d = $request->validate(['establishment_id' => ['nullable', 'integer'], 'category' => ['nullable', 'string', 'max:60']]);

        return response()->json($configuration->build($request->attributes->get('company'), isset($d['establishment_id']) ? (int) $d['establishment_id'] : null, $d['category'] ?? null));
    }
}
