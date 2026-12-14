<?php

declare(strict_types=1);

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

final class PayrollRetroAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $period = ['string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];
        // La période de versement n'est requise que pour appliquer le rappel (pas pour l'aperçu).
        $applying = ! $this->is('*/preview');

        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'source_period' => ['required', ...$period],
            'target_period' => [$applying ? 'required' : 'nullable', ...$period],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
