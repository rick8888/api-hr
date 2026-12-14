<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Domain\Currency\Models\ExchangeRate */
class ExchangeRateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'is_official' => $this->company_id === null,
            'base_currency' => $this->base_currency,
            'quote_currency' => $this->quote_currency,
            'rate' => (float) $this->rate,
            'rate_date' => $this->rate_date?->toDateString(),
            'source' => $this->source,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
