<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Models;

use App\Domain\Employee\Models\Employee;
use App\Domain\Shared\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pointage brut reçu d'une pointeuse (push ADMS) ou d'un fichier importé (2.5).
 *
 * punched_at est exprimé dans le fuseau de l'application (converti depuis
 * celui de la pointeuse).
 */
class AttendanceDevicePunch extends Model
{
    use BelongsToCompany;

    public const SOURCE_PUSH = 'push';

    public const SOURCE_FILE = 'file';

    /** Reçu, pas encore rapproché. */
    public const STATUS_PENDING = 'pending';

    /** Pris en compte dans une présence (arrivée, départ ou pause). */
    public const STATUS_APPLIED = 'applied';

    /** Non retenu : doublon, pointage intermédiaire, pause incohérente. */
    public const STATUS_IGNORED = 'ignored';

    /** Badge inconnu : à associer à un employé. */
    public const STATUS_UNMATCHED = 'unmatched';

    /** Refusé (période clôturée, employé inactif). */
    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPLIED,
        self::STATUS_IGNORED,
        self::STATUS_UNMATCHED,
        self::STATUS_REJECTED,
    ];

    /** États de pointage ZKTeco (touches de fonction de la pointeuse). */
    public const STATE_CHECK_IN = 0;

    public const STATE_CHECK_OUT = 1;

    public const STATE_BREAK_OUT = 2;

    public const STATE_BREAK_IN = 3;

    public const STATE_OVERTIME_IN = 4;

    public const STATE_OVERTIME_OUT = 5;

    protected $fillable = [
        'company_id',
        'attendance_device_id',
        'source',
        'device_pin',
        'employee_id',
        'punched_at',
        'punch_state',
        'verify_mode',
        'work_code',
        'status',
        'status_reason',
        'attendance_record_id',
        'import_batch',
    ];

    protected function casts(): array
    {
        return [
            'punched_at' => 'datetime',
            'punch_state' => 'integer',
            'verify_mode' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'attendance_device_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    public function isBreakState(): bool
    {
        return in_array($this->punch_state, [self::STATE_BREAK_OUT, self::STATE_BREAK_IN], true);
    }
}
