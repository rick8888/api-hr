<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Domain\Attendance\Models\AttendanceDevice */
class AttendanceDeviceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'serial_number' => $this->serial_number,
            'model' => $this->model,
            'site_id' => $this->site_id,
            'site_name' => $this->relationLoaded('site') ? $this->site?->name : null,
            'timezone' => $this->timezone,
            'effective_timezone' => $this->effectiveTimezone(),
            'allowed_ips' => $this->allowed_ips,
            'is_active' => (bool) $this->is_active,
            'is_online' => $this->isOnline(),
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
            'last_ip' => $this->last_ip,
            'firmware' => $this->firmware,
            'unmatched_count' => (int) ($this->unmatched_count ?? 0),
            'rejected_count' => (int) ($this->rejected_count ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
