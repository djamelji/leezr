<?php

namespace App\Modules\Core\Settings\Http\Requests;

use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldValidationService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $fixedRules = [
            'name' => ['required', 'string', 'max:255'],
        ];

        $company = $this->attributes->get('company');

        return array_merge(
            $fixedRules,
            FieldValidationService::rules(FieldDefinition::SCOPE_COMPANY, $company?->id, marketKey: $company?->market_key),
        );
    }

    /**
     * ADR-940 — a value for a field that is not active for this company was accepted (200) and silently dropped by the
     * field store : it is now refused, named, so the company knows its value was not recorded.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            $company = $this->attributes->get('company');
            $active = collect(array_keys(FieldValidationService::rules(FieldDefinition::SCOPE_COMPANY, $company?->id, marketKey: $company?->market_key)))
                ->filter(fn ($k) => str_starts_with($k, 'dynamic_fields.'))->map(fn ($k) => substr($k, strlen('dynamic_fields.')))->all();
            foreach (array_keys((array) $this->input('dynamic_fields', [])) as $code) {
                if (! in_array($code, $active, true)) {
                    $v->errors()->add('dynamic_fields.'.$code, __('company.field_not_active'));
                }
            }
        });
    }

    /** ADR-785 — field errors name the field as the user sees it (« Code APE (NAF) »), never a technical key. */
    public function attributes(): array
    {
        $locale = app()->getLocale();

        return FieldDefinition::whereNull('company_id')->where('scope', FieldDefinition::SCOPE_COMPANY)->get()
            ->mapWithKeys(fn (FieldDefinition $d) => ['dynamic_fields.'.$d->code => $d->resolvedLabel($locale)])
            ->all();
    }

    public function messages(): array
    {
        return [
            'dynamic_fields.naf_code.regex' => __('company.naf_format'),
            'dynamic_fields.*.regex' => __('company.field_format'),
        ];
    }
}
