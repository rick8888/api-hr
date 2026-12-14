<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Models;

use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Site;
use App\Domain\Shared\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trace brute d'un pointage (en ligne ou rejoué depuis la file hors-ligne).
 */
class AttendanceClockEvent extends Model
{
    use BelongsToCompany;

    public const TYPES = ['check_in', 'check_out', 'break_start', 'break_end'];

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    /** Anomalies qui rendent le pointage « à vérifier » par les RH. */
    public const FLAG_OFFLINE = 'offline';

    public const FLAG_NO_GPS = 'no_gps';

    public const FLAG_LOW_ACCURACY = 'low_accuracy';

    public const FLAG_OUTSIDE_SITE = 'outside_site';

    public const FLAG_CLOCK_SKEW = 'clock_skew';

    protected $fillable = [
        'company_id',
        'employee_id',
        'user_id',
        'attendance_record_id',
        'site_id',
        'type',
        'client_event_id',
        'occurred_at',
        'device_captured_at',
        'received_at',
        'offline',
        'sync_delay_minutes',
        'clock_skew_seconds',
        'latitude',
        'longitude',
        'accuracy_m',
        'gps_error',
        'distance_m',
        'flags',
        'status',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'device_captured_at' => 'datetime',
            'received_at' => 'datetime',
            'offline' => 'boolean',
            'sync_delay_minutes' => 'integer',
            'clock_skew_seconds' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'integer',
            'distance_m' => 'integer',
            'flags' => 'array',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
