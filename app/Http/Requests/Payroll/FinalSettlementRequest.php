<?php

declare(strict_types=1);

namespace App\Http\Requests\Payroll;

use App\Domain\Payroll\Models\FinalSettlement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FinalSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'termination_date' => ['required', 'date'],
            'reason' => ['required', 'string', Rule::in(FinalSettlement::REASONS)],
            'notice_worked' => ['sometimes', 'boolean'],
            'is_executive' => ['sometimes', 'boolean'],
            // Surcharges (convention collective, transaction, décision de justice).
            'notice_days' => ['nullable', 'numeric', 'min:0', 'max:365'],
            'leave_days' => ['nullable', 'numeric', 'min:0', 'max:365'],
            'severance_amount' => ['nullable', 'numeric', 'min:0'],
            'other_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
