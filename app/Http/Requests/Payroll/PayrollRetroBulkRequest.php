<?php

declare(strict_types=1);

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

/** Rappel collectif : aperçu (toute la société ou un département) puis application aux salariés cochés. */
final class PayrollRetroBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $applying = ! $this->is('*/bulk-preview');
        $period = ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

        return [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'source_period' => $period,
            'target_period' => $period,
            'department' => ['nullable', 'string', 'max:160'],
            'employee_ids' => [$applying ? 'required' : 'nullable', 'array', 'min:1', 'max:2000'],
            'employee_ids.*' => ['integer', 'distinct'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
