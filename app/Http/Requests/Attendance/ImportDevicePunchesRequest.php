<?php

declare(strict_types=1);

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

class ImportDevicePunchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // attlog.dat, CSV ou TXT exportés de la pointeuse ou de ZKTime / ZKBio.
            'file' => ['required', 'file', 'max:5120', 'extensions:dat,txt,csv,tsv'],
            'device_id' => ['nullable', 'integer'],
            'timezone' => ['nullable', 'string', 'timezone:all'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'file.extensions' => 'Fichier attendu : attlog.dat, .txt ou .csv exporté de la pointeuse.',
        ];
    }
}
