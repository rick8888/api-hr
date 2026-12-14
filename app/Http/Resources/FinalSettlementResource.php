<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Domain\Payroll\Models\FinalSettlement */
class FinalSettlementResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'termination_date' => $this->termination_date?->toDateString(),
            'reason' => $this->reason,
            'notice_worked' => (bool) $this->notice_worked,
            'payroll_period' => $this->payroll_period,
            'currency' => $this->currency,
            'seniority_years' => (float) $this->seniority_years,
            'average_monthly_salary' => (float) $this->average_monthly_salary,
            'daily_rate' => (float) $this->daily_rate,
            'notice_days' => (float) $this->notice_days,
            'notice_indemnity' => (float) $this->notice_indemnity,
            'leave_days' => (float) $this->leave_days,
            'leave_indemnity' => (float) $this->leave_indemnity,
            'severance_indemnity' => (float) $this->severance_indemnity,
            'other_amount' => (float) $this->other_amount,
            'total_gross' => (float) $this->total_gross,
            'status' => $this->status,
            'details' => $this->details,
            'notes' => $this->notes,
            'validated_at' => $this->validated_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
