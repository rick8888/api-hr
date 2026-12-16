<?php

declare(strict_types=1);

namespace App\Http\Requests\Tax;

use App\Domain\Tax\Models\LegalTax;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLegalTaxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $taxId = $this->route('legal_tax')?->id;
        $countryId = $this->input('country_id', $this->route('legal_tax')?->country_id);

        return [
            'country_id' => ['sometimes', 'integer', 'exists:countries,id'],
            'code' => [
                'sometimes',
                'string',
                'max:60',
                Rule::unique('legal_taxes', 'code')
                    ->where(fn ($q) => $q->where('country_id', $countryId))
                    ->ignore($taxId),
            ],
            'name' => ['sometimes', 'string', 'max:160'],
            'description' => ['nullable', 'string'],
            'type' => ['sometimes', Rule::in([
                LegalTax::TYPE_PERCENT,
                LegalTax::TYPE_PROGRESSIVE,
                LegalTax::TYPE_FIXED,
                LegalTax::TYPE_FORMULA,
            ])],
            'base_target' => ['sometimes', Rule::in(LegalTax::SUPPORTED_BASES)],
            'employer_rate' => ['nullable', 'numeric'],
            'employee_rate' => ['nullable', 'numeric'],
            'ceiling' => ['nullable', 'numeric', 'min:0'],
            'floor' => ['nullable', 'numeric', 'min:0'],
            'formula' => ['nullable', 'string', 'required_if:type,formula'],
            'employer_formula' => ['nullable', 'string', 'max:1000', new \App\Http\Rules\ValidPayrollFormula()],
            'applies_if' => ['nullable', 'string', 'max:1000', new \App\Http\Rules\ValidPayrollFormula()],
            'reduces_taxable' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            // Obligatoire pour corriger les paramètres de calcul déjà utilisés par des bulletins validés (3.2).
            'correction_reason' => ['nullable', 'string', 'min:10', 'max:500'],
            'sequence' => ['nullable', 'integer', 'min:0'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'brackets' => ['nullable', 'array'],
            'brackets.*.min_amount' => ['required_with:brackets', 'numeric', 'min:0'],
            'brackets.*.max_amount' => ['nullable', 'numeric', 'gte:brackets.*.min_amount'],
            'brackets.*.rate' => ['required_with:brackets', 'numeric', 'min:0'],
            'brackets.*.fixed_deduction' => ['nullable', 'numeric'],
            'brackets.*.sequence' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
