<?php

declare(strict_types=1);

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

final class PayrollAccountingSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $account = ['string', 'regex:/^[0-9A-Za-z]{2,20}$/'];

        return [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'journal' => ['nullable', 'string', 'regex:/^[0-9A-Za-z_-]{1,10}$/'],
            'accounts' => ['present', 'array'],
            'accounts.*' => ['nullable', ...$account],
            'codes' => ['present', 'array', 'max:200'],
            'codes.*.code' => ['required', 'string', 'max:64', 'distinct:ignore_case'],
            'codes.*.account' => ['required', ...$account],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'accounts.*.regex' => 'Un numéro de compte contient de 2 à 20 chiffres ou lettres.',
            'codes.*.account.regex' => 'Un numéro de compte contient de 2 à 20 chiffres ou lettres.',
            'codes.*.account.required' => 'Indiquez le compte de chaque rubrique ajoutée.',
            'codes.*.code.required' => 'Choisissez la rubrique de chaque ligne ajoutée.',
            'codes.*.code.distinct' => 'Une rubrique ne peut avoir qu’un seul compte.',
            'journal.regex' => 'Le code journal contient de 1 à 10 lettres ou chiffres.',
        ];
    }
}
