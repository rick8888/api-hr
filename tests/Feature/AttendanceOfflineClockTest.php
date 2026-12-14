<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\EmployeeProfileLinker;
use App\Domain\Attendance\Models\AttendanceClockEvent;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Site;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2.6 étapes C et D : pointage hors-ligne (heure du téléphone, rejeu,
 * délai maximum) et contrôles anti-fraude (GPS, zone, horloge).
 */
class AttendanceOfflineClockTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow(Carbon::parse('2030-03-12 10:00:00'));

        $this->actor = User::query()->where('email', 'employee@bravorh.com')->firstOrFail();
        $this->employee = app(EmployeeProfileLinker::class)->findOrCreateForUser($this->actor);
        AttendanceRecord::query()->withoutGlobalScopes()->where('employee_id', $this->employee->id)->forceDelete();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function records(): \Illuminate\Database\Eloquent\Builder
    {
        return AttendanceRecord::query()->withoutGlobalScopes()->where('employee_id', $this->employee->id);
    }

    public function test_online_check_in_keeps_server_time_and_records_gps(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', [
                'client_event_id' => 'evt-online-0001',
                'latitude' => -4.3217,
                'longitude' => 15.3125,
                'accuracy' => 12,
            ])
            ->assertOk()
            ->assertJsonPath('data.today.record.check_in', '10:00')
            ->assertJsonPath('data.today.record.needs_review', false);

        $event = AttendanceClockEvent::query()->withoutGlobalScopes()->sole();
        $this->assertSame('check_in', $event->type);
        $this->assertFalse($event->offline);
        $this->assertEqualsWithDelta(-4.3217, $event->latitude, 0.00001);
        $this->assertSame(12, $event->accuracy_m);
        $this->assertSame([], $event->flags);
    }

    public function test_offline_check_in_uses_corrected_device_time_and_is_flagged(): void
    {
        // Pointé hors connexion à 07:30 (heure du téléphone), envoyé à 10:00.
        // Le téléphone avance de 2 minutes : 07:30 → 07:28 recalé.
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', [
                'client_event_id' => 'evt-offline-0001',
                'captured_at' => '2030-03-12T07:30:00+00:00',
                'device_now' => '2030-03-12T10:02:00+00:00',
                'offline' => true,
                'gps_error' => 'timeout',
            ])
            ->assertOk()
            ->assertJsonPath('data.today.record.check_in', '07:28')
            ->assertJsonPath('data.today.record.needs_review', true);

        $record = $this->records()->sole();
        $this->assertEqualsCanonicalizing(['offline', 'no_gps'], $record->review_flags);

        $event = AttendanceClockEvent::query()->withoutGlobalScopes()->sole();
        $this->assertSame(152, $event->sync_delay_minutes);
        $this->assertSame(120, $event->clock_skew_seconds);
        $this->assertSame('timeout', $event->gps_error);
    }

    public function test_replaying_the_same_event_is_applied_only_once(): void
    {
        $payload = [
            'client_event_id' => 'evt-replay-0001',
            'captured_at' => '2030-03-12T08:00:00+00:00',
            'device_now' => '2030-03-12T10:00:00+00:00',
            'offline' => true,
        ];

        $this->actingAs($this->actor, 'sanctum')->postJson('/api/v1/attendance/check-in', $payload)->assertOk();
        // Réponse perdue : la file renvoie le même événement (sans clé HTTP).
        $this->actingAs($this->actor, 'sanctum')->postJson('/api/v1/attendance/check-in', $payload)
            ->assertOk()
            ->assertJsonPath('data.today.record.check_in', '08:00');

        $this->assertSame(1, AttendanceClockEvent::query()->withoutGlobalScopes()->count());
    }

    public function test_offline_punch_older_than_the_limit_is_refused_and_traced(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', [
                'client_event_id' => 'evt-old-0001',
                'captured_at' => '2030-03-08T08:00:00+00:00',
                'device_now' => '2030-03-12T10:00:00+00:00',
                'offline' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('captured_at');

        $this->assertSame(0, $this->records()->count());
        $event = AttendanceClockEvent::query()->withoutGlobalScopes()->sole();
        $this->assertSame(AttendanceClockEvent::STATUS_REJECTED, $event->status);

        // Le rejeu renvoie le même refus.
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', ['client_event_id' => 'evt-old-0001'])
            ->assertUnprocessable();
    }

    public function test_future_time_and_closed_payroll_period_are_refused(): void
    {
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', [
                'captured_at' => '2030-03-12T12:00:00+00:00',
            ])
            ->assertUnprocessable();

        // Pointé le 28/02 à 23:00 hors connexion, envoyé le 01/03 à 08:00 :
        // dans le délai, mais février est clôturé.
        Carbon::setTestNow(Carbon::parse('2030-03-01 08:00:00'));
        PayrollPeriodClosure::query()->create([
            'company_id' => $this->actor->company_id,
            'period' => '2030-02',
            'closed_at' => now(),
            'closed_by' => null,
        ]);
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', [
                'captured_at' => '2030-02-28T23:00:00+00:00',
                'device_now' => '2030-03-01T08:00:00+00:00',
            ])
            ->assertUnprocessable();

        $this->assertSame(0, $this->records()->count());
    }

    public function test_restricted_employee_outside_site_is_flagged_and_hr_can_mark_reviewed(): void
    {
        $site = Site::query()->withoutGlobalScopes()->where('company_id', $this->actor->company_id)->firstOrFail();
        $site->forceFill(['latitude' => -4.3217, 'longitude' => 15.3125, 'geofence_radius_m' => 200, 'is_active' => true])->save();
        $this->employee->forceFill([
            'metadata' => array_merge((array) $this->employee->metadata, ['attendance_type' => 'restricted']),
        ])->save();

        // ~1,1 km au nord du site.
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-in', [
                'latitude' => -4.3117,
                'longitude' => 15.3125,
                'accuracy' => 20,
            ])
            ->assertOk()
            ->assertJsonPath('data.today.record.needs_review', true);

        $record = $this->records()->sole();
        $this->assertSame(['outside_site'], $record->review_flags);
        $event = AttendanceClockEvent::query()->withoutGlobalScopes()->sole();
        $this->assertGreaterThan(1000, $event->distance_m);
        $this->assertNull($event->site_id);

        // Dans la zone : le site est rattaché, pas d'anomalie.
        $this->actingAs($this->actor, 'sanctum')
            ->postJson('/api/v1/attendance/check-out', [
                'latitude' => -4.3220,
                'longitude' => 15.3127,
                'accuracy' => 15,
            ])
            ->assertOk();
        $this->assertSame([], AttendanceClockEvent::query()->withoutGlobalScopes()->where('type', 'check_out')->sole()->flags);
        $this->assertSame($site->id, $record->fresh()->site_id);

        $admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/attendance-records?needs_review=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.clock_events.0.flags.0', 'outside_site');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/attendance-records/{$record->id}/review")
            ->assertOk()
            ->assertJsonPath('data.needs_review', false);

        $this->actingAs($this->actor, 'sanctum')
            ->patchJson("/api/v1/attendance-records/{$record->id}/review")
            ->assertForbidden();
    }

    public function test_leave_request_with_same_idempotency_key_is_created_once(): void
    {
        $leaveType = \App\Domain\Leave\Models\LeaveType::query()->create([
            'company_id' => $this->actor->company_id,
            'name' => 'Congé test hors-ligne',
            'code' => 'OFFTEST',
            'is_active' => true,
        ]);

        $payload = [
            'leave_type' => strtoupper((string) $leaveType->code),
            'duration_kind' => 'full',
            'start_date' => '2030-04-01',
            'end_date' => '2030-04-02',
            'total_days' => 2,
            'reason' => 'Offline queued request',
        ];

        $first = $this->actingAs($this->actor, 'sanctum')
            ->withHeader('Idempotency-Key', 'leave-key-000001')
            ->postJson('/api/v1/leave-requests', $payload);
        $first->assertSuccessful();

        $second = $this->actingAs($this->actor, 'sanctum')
            ->withHeader('Idempotency-Key', 'leave-key-000001')
            ->postJson('/api/v1/leave-requests', $payload);
        $second->assertSuccessful()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $second->json('data.id'));

        $this->assertSame(1, \App\Domain\Leave\Models\LeaveRequest::query()->withoutGlobalScopes()
            ->where('reason', 'like', 'Offline queued request%')->count());
    }
}
