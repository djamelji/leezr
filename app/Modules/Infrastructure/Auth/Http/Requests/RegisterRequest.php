<?php

namespace App\Modules\Infrastructure\Auth\Http\Requests;

use App\Core\Auth\PasswordPolicy;
use App\Core\Markets\Market;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Set Laravel locale from market for translated validation messages
        if ($marketKey = $this->input('market_key')) {
            $locale = Market::where('key', $marketKey)->value('locale');

            if ($locale) {
                app()->setLocale(substr($locale, 0, 2)); // "fr-FR" → "fr"
            }
        }
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', PasswordPolicy::rules()],
            'company_name' => ['required', 'string', 'max:255'],
            // Logistics Only : refusé côté serveur si le métier n'est pas proposé aux nouvelles inscriptions.
            'jobdomain_key' => ['required', 'string', \Illuminate\Validation\Rule::exists('jobdomains', 'key')->where('is_active', true)->where('signup_available', true)],
            'plan_key' => ['sometimes', 'nullable', 'string', Rule::in(PlanRegistry::keys())],
            'market_key' => ['sometimes', 'string', 'exists:markets,key'],
            'billing_interval' => ['sometimes', 'string', Rule::in(['monthly', 'yearly'])],
            'legal_status_key' => ['sometimes', 'nullable', 'string', 'max:50'],
            'dynamic_fields' => ['sometimes', 'array'],
            'dynamic_fields.*' => ['sometimes', 'nullable', 'string', 'max:500'],
            'addon_keys' => ['sometimes', 'array'],
            'addon_keys.*' => ['string', 'max:100'],
            'quote_hash' => ['nullable', 'string', 'size:64'], // MF-3A — the accepted terms (estimate fingerprint)
            'billing_same_as_company' => ['sometimes', 'boolean'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'funnel_id' => ['nullable', 'uuid'], // ADR-849 : journey id of the public registration funnel
            // ADR-918 : the convention the company confirmed (checked against the market at creation) and its sub-sector
            'convention_collective_id' => ['nullable', 'integer', 'exists:convention_collectives,id'],
            'convention_confirmed' => ['sometimes', 'boolean'],
            'convention_scope' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
        ];
    }

    public function messages(): array
    {
        $isFr = str_starts_with(app()->getLocale(), 'fr');

        return [
            'email.unique' => $isFr
                ? 'Un compte existe déjà avec cette adresse email. Connectez-vous ou utilisez une autre adresse.'
                : 'An account already exists with this email address. Please sign in or use a different email.',
        ];
    }
}
