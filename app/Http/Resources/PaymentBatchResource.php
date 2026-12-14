<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Domain\Payment\Models\PaymentBatch */
class PaymentBatchResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'period' => $this->period,
            'method' => $this->method,
            'operator' => $this->operator,
            'currency' => $this->currency,
            'items_count' => (int) $this->items_count,
            'total_amount' => (float) $this->total_amount,
            'status' => $this->status,
            'exported_at' => $this->exported_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'payroll_id' => $item->payroll_id,
                'employee_id' => $item->employee_id,
                'beneficiary_name' => $item->beneficiary_name,
                'account' => $item->account,
                'operator' => $item->operator,
                'amount' => (float) $item->amount,
                'currency' => $item->currency,
                'reference' => $item->reference,
            ])->values()),
        ];
    }
}
