<?php

declare(strict_types=1);

namespace App\Http\Requests\Company;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'super_admin';
    }

    protected function prepareForValidation(): void
    {
        $this->merge(StoreCompanyRequest::normalizeCnssFields($this->all()));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $companyId = $this->route('company')?->id;

        return [
            'country_id' => ['sometimes', 'integer', 'exists:countries,id'],
            'name' => ['sometimes', 'string', 'max:160'],
            'code' => [
                'sometimes',
                'string',
                'max:60',
                Rule::unique('companies', 'code')->ignore($companyId),
            ],
            'legal_name' => ['nullable', 'string', 'max:160'],
            'tax_id' => ['nullable', 'string', 'max:80'],
            'vat_number' => ['nullable', 'string', 'max:80'],
            'registration_number' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:180'],
            'phone' => ['nullable', 'string', 'max:40'],
            'currency' => ['nullable', 'string', 'size:3'],
            'is_active' => ['nullable', 'boolean'],
            'subdomain' => ['nullable', 'string', 'max:80'],
            'legal_form' => ['nullable', 'string', 'max:40'],
            'industry' => ['nullable', 'string', 'max:80'],
            'founded_at' => ['nullable', 'date'],
            'language' => ['nullable', 'string', 'max:5'],
            'timezone' => ['nullable', 'string', 'max:60'],
            'headcount_range' => ['nullable', 'string', 'max:20'],
            'plan' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'string', 'max:255'],
            'cnss_affiliation_number' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'cnss_city_code' => ['nullable', 'digits_between:1,3'],
            'address' => ['nullable', 'array'],
            'address.street' => ['nullable', 'string', 'max:255'],
            'address.city' => ['nullable', 'string', 'max:120'],
            'address.postal_code' => ['nullable', 'string', 'max:20'],
            'address.state' => ['nullable', 'string', 'max:120'],
            'primary_contact' => ['nullable', 'array'],
            'primary_contact.title' => ['nullable', 'string', 'max:10'],
            'primary_contact.first_name' => ['nullable', 'string', 'max:120'],
            'primary_contact.last_name' => ['nullable', 'string', 'max:120'],
            'primary_contact.job_title' => ['nullable', 'string', 'max:160'],
            'primary_contact.email' => ['nullable', 'email', 'max:180'],
            'primary_contact.phone' => ['nullable', 'string', 'max:40'],
            'primary_contact.mobile' => ['nullable', 'string', 'max:40'],
            'primary_contact.language' => ['nullable', 'string', 'max:5'],
            'primary_contact.role' => ['nullable', 'string', 'in:tenant'],
            'primary_contact.password' => ['nullable', 'string', 'min:8'],
        ];
    }
}
