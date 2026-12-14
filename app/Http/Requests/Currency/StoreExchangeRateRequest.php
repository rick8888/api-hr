<?php

declare(strict_types=1);

namespace App\Http\Requests\Currency;

use Illuminate\Foundation\Http\FormRequest;

class StoreExchangeRateRequest extends FormRequest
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
            'base_currency' => ['required', 'string', 'size:3', 'different:quote_currency'],
            'quote_currency' => ['required', 'string', 'size:3'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'rate_date' => ['required', 'date'],
            'source' => ['nullable', 'string', 'max:40'],
        ];
    }
}
