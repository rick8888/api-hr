<?php

declare(strict_types=1);

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Contexte facultatif d'un pointage : identifiant d'événement (anti-doublon),
 * heure du téléphone (pointage fait hors connexion), position GPS.
 */
class ClockEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'client_event_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'captured_at' => ['nullable', 'date'],
            'device_now' => ['nullable', 'date'],
            'offline' => ['nullable', 'boolean'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'gps_error' => ['nullable', 'string', 'in:denied,unavailable,timeout,unsupported'],
        ];
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return $this->validated();
    }
}
