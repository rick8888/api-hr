<?php

declare(strict_types=1);

namespace App\Domain\Attendance\Models;

use App\Domain\Organization\Models\Site;
use App\Domain\Shared\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Pointeuse biométrique (ZKTeco) déclarée par la société (2.5).
 *
 * Elle est reconnue par son numéro de série lorsqu'elle envoie ses pointages
 * (protocole ADMS / « push ») ; les heures qu'elle transmet sont exprimées
 * dans son fuseau horaire (timezone, à défaut celui de l'application).
 */
class AttendanceDevice extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    /** Sans nouvelle depuis ce délai, la pointeuse est considérée hors ligne. */
    public const ONLINE_THRESHOLD_MINUTES = 10;

    protected $fillable = [
        'company_id',
        'site_id',
        'name',
        'serial_number',
        'model',
        'timezone',
        'allowed_ips',
        'is_active',
        'last_seen_at',
        'last_ip',
        'last_attlog_stamp',
        'firmware',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function punches(): HasMany
    {
        return $this->hasMany(AttendanceDevicePunch::class);
    }

    public function effectiveTimezone(): string
    {
        return filled($this->timezone) ? (string) $this->timezone : (string) config('app.timezone');
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->greaterThan(now()->subMinutes(self::ONLINE_THRESHOLD_MINUTES));
    }

    /** Adresse IP autorisée (liste vide = toutes). */
    public function acceptsIp(?string $ip): bool
    {
        $allowed = array_filter(array_map('trim', explode(',', (string) $this->allowed_ips)));

        return $allowed === [] || ($ip !== null && in_array($ip, $allowed, true));
    }
}
