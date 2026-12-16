<?php

declare(strict_types=1);

namespace App\Http\Requests\Payroll;

use App\Application\Services\PayrollSimulationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PayrollSimulationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'mode' => ['required', Rule::in([PayrollSimulationService::MODE_GROSS_TO_NET, PayrollSimulationService::MODE_NET_TO_GROSS])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'currency' => ['nullable', 'string', 'size:3'],
            'period' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'dependents' => ['nullable', 'integer', 'min:0', 'max:20'],
            'is_expatriate' => ['nullable', 'boolean'],
            'seniority_years' => ['nullable', 'numeric', 'min:0', 'max:60'],
            // Document PDF uniquement.
            'candidate_name' => ['nullable', 'string', 'max:160'],
            'job_title' => ['nullable', 'string', 'max:160'],
            'show_employer_cost' => ['nullable', 'boolean'],
            'components' => ['nullable', 'array', 'max:50'],
            'components.*.id' => ['required', 'integer'],
            'components.*.amount' => ['nullable', 'numeric', 'min:0'],
            'components.*.rate' => ['nullable', 'numeric', 'min:0', 'max:10'],
        ];
    }
}
