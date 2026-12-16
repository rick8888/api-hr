<?php

declare(strict_types=1);

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAttendanceDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'serial_number' => ['sometimes', 'required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'model' => ['nullable', 'string', 'max:80'],
            'site_id' => ['nullable', 'integer'],
            'timezone' => ['nullable', 'string', 'timezone:all'],
            'allowed_ips' => ['nullable', 'string', 'max:255', 'regex:/^[0-9a-fA-F:.,\s]*$/'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
