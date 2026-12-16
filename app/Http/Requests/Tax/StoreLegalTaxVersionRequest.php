<?php

declare(strict_types=1);

namespace App\Http\Requests\Tax;

use Illuminate\Foundation\Http\FormRequest;

final class StoreLegalTaxVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Premier jour d'un mois : une version vaut pour des mois de paie entiers.
            'effective_from' => ['required', 'date_format:Y-m-d', 'ends_with:-01'],
            'employer_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'employee_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'ceiling' => ['nullable', 'numeric', 'min:0'],
            'floor' => ['nullable', 'numeric', 'min:0'],
            'formula' => ['nullable', 'string', 'max:1000'],
            'employer_formula' => ['nullable', 'string', 'max:1000'],
            'applies_if' => ['nullable', 'string', 'max:255'],
            'brackets' => ['nullable', 'array', 'max:30'],
            'brackets.*.min_amount' => ['required', 'numeric', 'min:0'],
            'brackets.*.max_amount' => ['nullable', 'numeric', 'min:0'],
            'brackets.*.rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'brackets.*.fixed_deduction' => ['nullable', 'numeric', 'min:0'],
            'legal_reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'effective_from.ends_with' => 'La date d’effet doit être le premier jour d’un mois.',
            'employer_rate.max' => 'Un taux s’exprime entre 0 et 1 (ex. 0,05 pour 5 %).',
            'employee_rate.max' => 'Un taux s’exprime entre 0 et 1 (ex. 0,05 pour 5 %).',
            'brackets.*.rate.max' => 'Un taux de tranche s’exprime entre 0 et 1.',
        ];
    }
}
