<?php

declare(strict_types=1);

namespace App\Http\Requests\Payroll;

use App\Domain\Payment\Models\PaymentBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreparePaymentBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'method' => ['required', 'string', Rule::in(PaymentBatch::METHODS)],
            'operator' => ['nullable', 'string', 'max:40'],
        ];
    }
}
