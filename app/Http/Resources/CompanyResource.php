<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Domain\Company\Models\Company */
class CompanyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $settings = is_array($this->settings) ? $this->settings : [];
        $address = is_array($settings['address'] ?? null) ? $settings['address'] : [];
        $profileFields = [
            'name' => $this->name,
            'phone' => $this->phone,
            'website' => $settings['website'] ?? null,
            'tax_id' => $settings['vat_number'] ?? $this->tax_id,
            'address.street' => $address['street'] ?? null,
            'address.city' => $address['city'] ?? null,
            'address.state' => $address['state'] ?? null,
            'address.postal_code' => $address['postal_code'] ?? null,
        ];
        $missingProfileFields = array_keys(array_filter(
            $profileFields,
            static fn (mixed $value): bool => ! is_string($value) || trim($value) === '',
        ));
        $totalProfileFields = count($profileFields);

        return [
            'id' => $this->id,
            'country_id' => $this->country_id,
            'name' => $this->name,
            'code' => $this->code,
            'legal_name' => $this->legal_name,
            'tax_id' => $this->tax_id,
            'vat_number' => $settings['vat_number'] ?? $this->tax_id,
            'registration_number' => $this->registration_number,
            'email' => $this->email,
            'phone' => $this->phone,
            'currency' => $this->currency,
            'is_active' => (bool) $this->is_active,
            'country' => $this->whenLoaded('country', fn () => $this->country->name),
            'country_code' => $this->whenLoaded('country', fn () => $this->country->code),
            'subdomain' => $settings['subdomain'] ?? strtolower((string) $this->code),
            'legal_form' => $settings['legal_form'] ?? null,
            'industry' => $settings['industry'] ?? null,
            'founded_at' => $settings['founded_at'] ?? null,
            'language' => $settings['language'] ?? 'fr',
            'timezone' => $settings['timezone'] ?? null,
            'headcount_range' => $settings['headcount_range'] ?? null,
            'plan' => $settings['plan'] ?? 'Starter',
            'website' => $settings['website'] ?? null,
            'cnss_affiliation_number' => $settings['cnss_affiliation_number'] ?? null,
            'cnss_city_code' => $settings['cnss_city_code'] ?? null,
            'address' => $settings['address'] ?? [
                'street' => '',
                'city' => '',
                'postal_code' => '',
                'state' => '',
            ],
            'profile_completion' => [
                'percentage' => (int) round((($totalProfileFields - count($missingProfileFields)) / $totalProfileFields) * 100),
                'completed_fields' => $totalProfileFields - count($missingProfileFields),
                'total_fields' => $totalProfileFields,
                'missing_fields' => $missingProfileFields,
            ],
            'primary_contact' => $settings['primary_contact'] ?? null,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
