<?php

namespace App\Company\Http\Requests;

use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldOwnership;
use App\Core\Fields\FieldValidationService;
use App\Core\Workforce\ContractualIdentityLock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $fixedRules = [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'string',
                'email',
                'max:255',
                Rule::unique('users')->ignore($this->user()->id),
            ],
        ];

        $company = $this->attributes->get('company');

        // ADR-169: validate all field categories (no longer restricted to base)
        $dynamic = FieldValidationService::rules(
            FieldDefinition::SCOPE_COMPANY_USER,
            $company?->id,
            marketKey: $company?->market_key,
            requiredOwner: FieldOwnership::PERSON, // MF-2 (J-02) : an employer-kept field never blocks the person's own save
        );
        // MF-2 (J-02) — a field the contract LOCKS for the person (ADR-787 : she asks the company to change it) cannot be
        // filled by her either : empty, it is never required here (HR completes it ; a change is still refused by the lock)
        $locked = ContractualIdentityLock::describe($this->user())['fields'];
        foreach ($locked as $code) {
            if (isset($dynamic["dynamic_fields.{$code}"])) {
                $dynamic["dynamic_fields.{$code}"] = array_map(fn ($r) => $r === 'required' ? 'nullable' : $r, (array) $dynamic["dynamic_fields.{$code}"]);
            }
        }

        return array_merge($fixedRules, $dynamic);
    }
}
