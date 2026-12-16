<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\EmployeeProfileLinker;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceDevicePunch;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\Shift;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\PayrollPeriodClosure;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * 2.5 : pointeuses ZKTeco (push ADMS, import de fichier, rapprochement).
 */
class AttendanceDeviceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $employee;

    private AttendanceDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow(Carbon::parse('2030-03-12 20:00:00'));

        $this->admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $user = User::query()->where('email', 'employee@bravorh.com')->firstOrFail();
        $this->employee = app(EmployeeProfileLinker::class)->findOrCreateForUser($user);
        $this->employee->forceFill(['device_pin' => '42', 'metadata' => array_merge($this->employee->metadata ?? [], ['shift_id' => null])])->save();
        AttendanceRecord::query()->withoutGlobalScopes()->where('employee_id', $this->employee->id)->forceDelete();

        $this->device = AttendanceDevice::query()->create([
            'company_id' => $this->admin->company_id,
            'name' => 'Entrée principale',
            'serial_number' => 'CKJF201960001',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function record(string $date): ?AttendanceRecord
    {
        return AttendanceRecord::query()->withoutGlobalScopes()
            ->where('employee_id', $this->employee->id)
            ->whereDate('attendance_date', $date)
            ->first();
    }

    private function push(string $body, string $serial = 'CKJF201960001', string $stamp = '100'): \Illuminate\Testing\TestResponse
    {
        return $this->call(
            'POST',
            '/iclock/cdata?SN='.$serial.'&table=ATTLOG&Stamp='.$stamp,
            [], [], [], ['CONTENT_TYPE' => 'text/plain'],
            $body,
        );
    }

    public function test_handshake_requires_a_declared_device(): void
    {
        $this->get('/iclock/cdata?SN=UNKNOWN&options=all')->assertForbidden();

        $response = $this->get('/iclock/cdata?SN=ckjf201960001&options=all&pushver=2.4.1');
        $response->assertOk();
        $this->assertStringContainsString('GET OPTION FROM: CKJF201960001', $response->getContent());
        $this->assertStringContainsString('ATTLOGStamp=0', $response->getContent());

        $this->device->refresh();
        $this->assertNotNull($this->device->last_seen_at);
        $this->assertSame('2.4.1', $this->device->firmware);

        $this->device->update(['allowed_ips' => '10.0.0.5']);
        $this->get('/iclock/getrequest?SN=CKJF201960001')->assertForbidden();
    }

    public function test_pushed_punches_build_the_day_first_in_last_out(): void
    {
        $body = implode("\n", [
            "42\t2030-03-12 07:58:10\t0\t1\t0\t0",
            "42\t2030-03-12 07:59:00\t0\t1\t0\t0",   // doublon (< 2 min)
            "42\t2030-03-12 12:30:00\t0\t1\t0\t0",   // intermédiaire
            "42\t2030-03-12 17:05:44\t0\t1\t0\t0",
        ]);

        $this->push($body)->assertOk()->assertSee('OK: 4');

        $record = $this->record('2030-03-12');
        $this->assertNotNull($record);
        $this->assertSame('07:58', substr((string) $record->check_in, 0, 5));
        $this->assertSame('17:05', substr((string) $record->check_out, 0, 5));

        $statuses = AttendanceDevicePunch::query()->withoutGlobalScopes()->orderBy('punched_at')->pluck('status')->all();
        $this->assertSame(['applied', 'ignored', 'ignored', 'applied'], $statuses);
        $this->assertSame('100', $this->device->refresh()->last_attlog_stamp);

        // Renvoi identique (réponse perdue) : aucun doublon.
        $this->push($body)->assertOk();
        $this->assertSame(4, AttendanceDevicePunch::query()->withoutGlobalScopes()->count());
    }

    public function test_device_departure_completes_a_mobile_check_in(): void
    {
        AttendanceRecord::query()->create([
            'company_id' => $this->admin->company_id,
            'employee_id' => $this->employee->id,
            'attendance_date' => '2030-03-12',
            'check_in' => '07:45',
            'status' => 'on_time',
        ]);

        $this->push("42\t2030-03-12 17:30:00\t0\t1\t0\t0")->assertOk();

        $record = $this->record('2030-03-12');
        $this->assertSame('07:45', substr((string) $record->check_in, 0, 5));
        $this->assertSame('17:30', substr((string) $record->check_out, 0, 5));
        $this->assertSame(1, AttendanceRecord::query()->withoutGlobalScopes()->where('employee_id', $this->employee->id)->count());
    }

    public function test_overnight_shift_punches_belong_to_the_starting_day_and_device_timezone_is_applied(): void
    {
        $shift = Shift::query()->create([
            'company_id' => $this->admin->company_id,
            'name' => 'Nuit',
            'code' => 'NUIT',
            'start_time' => '22:00',
            'end_time' => '06:00',
            'working_days' => Shift::WEEKDAYS,
            'is_active' => true,
        ]);
        $this->employee->forceFill(['metadata' => array_merge($this->employee->metadata ?? [], ['shift_id' => $shift->id])])->save();
        // Pointeuse à Lubumbashi (UTC+2), application en UTC.
        $this->device->update(['timezone' => 'Africa/Lubumbashi']);

        $this->push(implode("\n", [
            "42\t2030-03-11 22:10:00\t0\t1\t0\t0",  // 20:10 UTC
            "42\t2030-03-12 08:15:00\t1\t1\t0\t0",  // 06:15 UTC, sortie
        ]))->assertOk();

        $record = $this->record('2030-03-11');
        $this->assertNotNull($record);
        $this->assertNull($this->record('2030-03-12'));
        $this->assertSame('20:10', substr((string) $record->check_in, 0, 5));
        $this->assertSame('06:15', substr((string) $record->check_out, 0, 5));
        $this->assertSame((int) $shift->id, (int) $record->shift_id);
        $this->assertSame(15, (int) $record->overtime_minutes);
    }

    public function test_unknown_badge_is_kept_then_applied_once_mapped(): void
    {
        $this->push(implode("\n", [
            "907\t2030-03-12 08:00:00\t0\t1\t0\t0",
            "907\t2030-03-12 16:00:00\t0\t1\t0\t0",
        ]))->assertOk();
        $this->assertSame(2, AttendanceDevicePunch::query()->withoutGlobalScopes()->where('status', 'unmatched')->count());

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/attendance-devices/punches?status=unmatched')
            ->assertOk()
            ->assertJsonPath('meta.counts.unmatched', 2)
            ->assertJsonCount(2, 'data');

        $other = Employee::query()->withoutGlobalScopes()
            ->where('company_id', $this->admin->company_id)
            ->whereKeyNot($this->employee->id)
            ->firstOrFail();

        // Badge déjà pris par un autre employé : refusé.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/attendance-devices/map-pin', ['device_pin' => '0042', 'employee_id' => $other->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('device_pin');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/attendance-devices/map-pin', ['device_pin' => '907', 'employee_id' => $other->id])
            ->assertOk()
            ->assertJsonPath('data.applied', 2);

        $record = AttendanceRecord::query()->withoutGlobalScopes()
            ->where('employee_id', $other->id)->whereDate('attendance_date', '2030-03-12')->firstOrFail();
        $this->assertSame('08:00', substr((string) $record->check_in, 0, 5));
        $this->assertSame('16:00', substr((string) $record->check_out, 0, 5));
    }

    public function test_closed_period_punches_are_refused(): void
    {
        PayrollPeriodClosure::query()->create([
            'company_id' => $this->admin->company_id,
            'period' => '2030-02',
            'closed_at' => now(),
            'closed_by' => null,
        ]);

        $this->push("42\t2030-02-27 08:00:00\t0\t1\t0\t0")->assertOk();

        $punch = AttendanceDevicePunch::query()->withoutGlobalScopes()->sole();
        $this->assertSame('rejected', $punch->status);
        $this->assertStringContainsString('clôturée', (string) $punch->status_reason);
        $this->assertNull($this->record('2030-02-27'));
    }

    public function test_hr_imports_a_zkteco_csv_export(): void
    {
        $csv = implode("\r\n", [
            'AC-No.;Name;Time;State',
            '42;Employe;12/03/2030 08:02:00;C/In',
            '42;Employe;12/03/2030 16:55:00;C/Out',
            '42;Employe;31/02/2030 08:00:00;C/In',   // date impossible
        ]);
        $file = UploadedFile::fake()->createWithContent('export.csv', $csv);

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/attendance-devices/import', ['file' => $file, 'device_id' => $this->device->id], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.applied', 2)
            ->assertJsonPath('data.invalid', 1);

        $record = $this->record('2030-03-12');
        $this->assertSame('08:02', substr((string) $record->check_in, 0, 5));
        $this->assertSame('16:55', substr((string) $record->check_out, 0, 5));
        $this->assertSame('file', AttendanceDevicePunch::query()->withoutGlobalScopes()->first()->source);
    }

    public function test_hr_imports_an_attlog_dat_file(): void
    {
        $dat = "        42\t2030-03-12 07:30:00\t1\t0\t1\t0\n        42\t2030-03-12 15:45:00\t1\t1\t1\t0\n";
        $file = UploadedFile::fake()->createWithContent('1_attlog.dat', $dat);

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/attendance-devices/import', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 2);

        $record = $this->record('2030-03-12');
        $this->assertSame('07:30', substr((string) $record->check_in, 0, 5));
        $this->assertSame('15:45', substr((string) $record->check_out, 0, 5));
    }

    /** @return array<int, array{string, ?string, int}> */
    private function breaks(AttendanceRecord $record): array
    {
        return $record->breaks()->orderBy('started_at')->get()
            ->map(fn ($b) => [$b->started_at->format('H:i'), $b->ended_at?->format('H:i'), (int) $b->duration_minutes])
            ->all();
    }

    public function test_break_punches_become_breaks_and_are_rebuilt(): void
    {
        $this->push(implode("\n", [
            "42\t2030-03-12 08:00:00\t0\t1\t0\t0",
            "42\t2030-03-12 12:00:00\t2\t1\t0\t0",
            "42\t2030-03-12 12:00:30\t2\t1\t0\t0",   // doublon
        ]))->assertOk();
        $this->assertSame([['12:00', null, 0]], $this->breaks($this->record('2030-03-12')));

        // Départ sans fin de pause : la pause se ferme au départ.
        $this->push("42\t2030-03-12 17:00:00\t1\t1\t0\t0")->assertOk();
        $this->assertSame([['12:00', '17:00', 300]], $this->breaks($this->record('2030-03-12')));

        // La fin de pause arrive en retard : la journée est recalculée.
        $this->push(implode("\n", [
            "42\t2030-03-12 12:45:00\t3\t1\t0\t0",
            "42\t2030-03-12 15:00:00\t3\t1\t0\t0",   // fin sans début
        ]))->assertOk();
        $record = $this->record('2030-03-12');
        $this->assertSame([['12:00', '12:45', 45]], $this->breaks($record));
        $this->assertSame('17:00', substr((string) $record->check_out, 0, 5));

        $statuses = AttendanceDevicePunch::query()->withoutGlobalScopes()->orderBy('punched_at')->pluck('status')->all();
        $this->assertSame(['applied', 'applied', 'ignored', 'applied', 'ignored', 'applied'], $statuses);
    }

    public function test_device_breaks_do_not_duplicate_mobile_breaks(): void
    {
        $record = AttendanceRecord::query()->create([
            'company_id' => $this->admin->company_id,
            'employee_id' => $this->employee->id,
            'attendance_date' => '2030-03-12',
            'check_in' => '07:45',
            'status' => 'on_time',
        ]);
        $record->breaks()->create(['started_at' => '2030-03-12 10:00:00'])->finish(Carbon::parse('2030-03-12 10:15:00'));
        $record->breaks()->create(['started_at' => '2030-03-12 12:00:00']);

        $this->push(implode("\n", [
            "42\t2030-03-12 10:01:00\t2\t1\t0\t0",  // même pause que sur mobile
            "42\t2030-03-12 10:14:00\t3\t1\t0\t0",
            "42\t2030-03-12 12:30:00\t3\t1\t0\t0",  // termine la pause mobile
        ]))->assertOk();
        // Nouveau passage : le résultat ne change pas.
        $this->push("42\t2030-03-12 17:00:00\t1\t1\t0\t0")->assertOk();

        $this->assertSame([['10:00', '10:15', 15], ['12:00', '12:30', 30]], $this->breaks($record));
        $statuses = AttendanceDevicePunch::query()->withoutGlobalScopes()->orderBy('punched_at')->pluck('status')->all();
        $this->assertSame(['ignored', 'ignored', 'applied', 'applied'], $statuses);
    }

    public function test_break_without_arrival_is_not_used(): void
    {
        $this->push("42\t2030-03-12 12:00:00\t2\t1\t0\t0")->assertOk();

        $this->assertNull($this->record('2030-03-12'));
        $this->assertSame('ignored', AttendanceDevicePunch::query()->withoutGlobalScopes()->sole()->status);
    }

    public function test_device_pin_is_managed_from_the_employee_record(): void
    {
        $other = Employee::query()->withoutGlobalScopes()
            ->where('company_id', $this->admin->company_id)
            ->whereKeyNot($this->employee->id)
            ->firstOrFail();
        $url = '/api/v1/employees/'.$other->id;
        $this->push("907\t2030-03-12 08:00:00\t0\t1\t0\t0")->assertOk();

        $this->actingAs($this->admin, 'sanctum');
        $this->putJson($url, ['device_pin' => '042'])->assertUnprocessable()->assertJsonValidationErrors('device_pin');

        // Le code saisi reprend les pointages en attente.
        $this->putJson($url, ['device_pin' => '907'])->assertOk()->assertJsonPath('data.device_pin', '907');
        $this->assertSame('applied', AttendanceDevicePunch::query()->withoutGlobalScopes()->sole()->status);

        // Une autre modification ne touche pas au code ; une valeur vide l'efface.
        $this->putJson($url, ['phone' => '+243810000000'])->assertOk()->assertJsonPath('data.device_pin', '907');
        $this->putJson($url, ['device_pin' => null])->assertOk()->assertJsonPath('data.device_pin', null);
    }

    public function test_badge_of_a_deleted_employee_can_be_reused(): void
    {
        $this->employee->delete();
        $this->push("42\t2030-03-12 08:00:00\t0\t1\t0\t0")->assertOk();
        $this->assertSame('unmatched', AttendanceDevicePunch::query()->withoutGlobalScopes()->sole()->status);

        $csv = "matricule;first_name;last_name;email;device_pin\nEMP-NEW;Grace;Ilunga;grace.ilunga@example.com;42\n";
        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/employees/import', ['file' => UploadedFile::fake()->createWithContent('e.csv', $csv)], ['Accept' => 'application/json'])
            ->assertOk();

        $new = Employee::query()->withoutGlobalScopes()->where('matricule', 'EMP-NEW')->firstOrFail();
        $this->assertSame('42', $new->device_pin);
        $punch = AttendanceDevicePunch::query()->withoutGlobalScopes()->sole();
        $this->assertSame('applied', $punch->status);
        $this->assertSame((int) $new->id, (int) $punch->employee_id);
    }

    public function test_device_crud_is_scoped_to_the_company(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/attendance-devices', ['name' => 'Doublon', 'serial_number' => 'ckjf201960001'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('serial_number');

        $id = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/attendance-devices', [
                'name' => 'Dépôt Matadi',
                'serial_number' => 'AEWD123',
                'timezone' => 'Africa/Kinshasa',
            ])
            ->assertCreated()
            ->assertJsonPath('data.serial_number', 'AEWD123')
            ->assertJsonPath('data.is_online', false)
            ->json('data.id');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/attendance-devices')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson('/api/v1/attendance-devices/'.$id, ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $employeeUser = User::query()->where('email', 'employee@bravorh.com')->firstOrFail();
        $this->actingAs($employeeUser, 'sanctum')
            ->getJson('/api/v1/attendance-devices')
            ->assertForbidden();

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson('/api/v1/attendance-devices/'.$id)
            ->assertNoContent();
    }
}
