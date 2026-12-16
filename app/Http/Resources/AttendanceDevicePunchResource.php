<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Domain\Attendance\Models\AttendanceDevicePunch */
class AttendanceDevicePunchResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $employee = $this->relationLoaded('employee') ? $this->employee : null;
        $device = $this->relationLoaded('device') ? $this->device : null;

        return [
            'id' => $this->id,
            'source' => $this->source,
            'device_id' => $this->attendance_device_id,
            'device_name' => $device?->name,
            'device_pin' => $this->device_pin,
            'employee_id' => $this->employee_id,
            'employee_name' => $employee ? trim($employee->first_name.' '.$employee->last_name) : null,
            'employee_matricule' => $employee?->matricule,
            'punched_at' => $this->punched_at?->toIso8601String(),
            'punch_date' => $this->punched_at?->toDateString(),
            'punch_time' => $this->punched_at?->format('H:i:s'),
            'punch_state' => $this->punch_state,
            'verify_mode' => $this->verify_mode,
            'work_code' => $this->work_code,
            'status' => $this->status,
            'status_reason' => $this->status_reason,
            'attendance_record_id' => $this->attendance_record_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
