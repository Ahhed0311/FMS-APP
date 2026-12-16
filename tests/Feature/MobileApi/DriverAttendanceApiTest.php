<?php

namespace Tests\Feature\MobileApi;

use App\Models\Driver;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;

/**
 * Driver Attendance through the mobile API, checked against the portal's own
 * screens. See MobileApiTestCase for how these run.
 */
class DriverAttendanceApiTest extends MobileApiTestCase
{
    public function test_the_list_shows_the_same_records_and_totals_as_the_portal(): void
    {
        $from = now()->subMonths(2)->startOfMonth()->toDateString();
        $to = now()->toDateString();

        $web = $this->get("/driverAttendances?from_date=$from&to_date=$to")->assertOk();
        $api = $this->api('GET', "driver-attendances?from_date=$from&to_date=$to&per_page=200")->assertOk();

        $this->assertSame($web->viewData('driverAttendances')->count(), $api->json('summary.total'));
        $this->assertSame($web->viewData('absentCount'), $api->json('summary.absent_count'));
        $this->assertSame($web->viewData('presentCount'), $api->json('summary.present_count'));
        $this->assertSame(
            $web->viewData('driverAttendances')->take(200)->pluck('id')->all(),
            collect($api->json('data'))->pluck('id')->all()
        );
    }

    public function test_the_marking_sheet_lists_the_same_drivers_and_statuses_as_the_portal(): void
    {
        $web = $this->get('/driverAttendances/create')->assertOk();
        $api = $this->api('GET', 'driver-attendances/form-data')->assertOk();

        $this->assertSame(
            $web->viewData('drivers')->pluck('id')->all(),
            collect($api->json('drivers'))->pluck('id')->all()
        );
        $this->assertSame(
            $web->viewData('driver_attendance_status')->all(),
            collect($api->json('statuses'))->pluck('name', 'id')->all()
        );
        $this->assertSame($web->viewData('replaceStatusId'), $api->json('replace_status_id'));
    }

    public function test_marking_attendance_saves_exactly_what_the_portal_saves(): void
    {
        $drivers = $this->regularDriversWithVehicles(3);
        $date = $this->freeDate('drivers_attendances', 'driver_id', $drivers->pluck('id')->all());
        $statuses = [1, 2, 7]; // Present, Absent, OFF

        $fromPortal = $this->tryAndUndo(function () use ($drivers, $statuses, $date) {
            $this->post('/driverAttendances', [
                'date' => $date,
                'marked_row_count' => 3,
                'driver_id' => $drivers->pluck('id')->all(),
                'status' => $statuses,
            ])->assertSessionHasNoErrors()->assertRedirect();
        }, fn () => $this->snapshot($date, $drivers));

        $fromApi = $this->tryAndUndo(function () use ($drivers, $statuses, $date) {
            $this->api('POST', 'driver-attendances', [
                'date' => $date,
                'rows' => $drivers->values()->map(fn ($driver, $i) => [
                    'driver_id' => $driver->id,
                    'status_id' => $statuses[$i],
                ])->all(),
            ])->assertCreated()->assertJson(['saved' => 3]);
        }, fn () => $this->snapshot($date, $drivers));

        $this->assertCount(3, $fromApi['attendance']);
        $this->assertEquals($fromPortal, $fromApi);
    }

    public function test_a_replacement_saves_exactly_what_the_portal_saves(): void
    {
        [$vehicle, $poolDriver] = $this->vehicleWithPoolDriver();
        $mainDriver = $vehicle->primaryDriver;
        $drivers = collect([$mainDriver, $poolDriver]);
        $date = $this->freeDate('drivers_attendances', 'driver_id', $drivers->pluck('id')->all());

        $fromPortal = $this->tryAndUndo(function () use ($mainDriver, $poolDriver, $date) {
            $this->post('/driverAttendances', [
                'date' => $date,
                'driver_id' => [$mainDriver->id],
                'status' => [4],
                'replacement_driver_id' => [$poolDriver->id],
            ])->assertSessionHasNoErrors()->assertRedirect();
        }, fn () => $this->snapshot($date, $drivers, $vehicle));

        $fromApi = $this->tryAndUndo(function () use ($mainDriver, $poolDriver, $date) {
            $this->api('POST', 'driver-attendances', [
                'date' => $date,
                'rows' => [[
                    'driver_id' => $mainDriver->id,
                    'status_id' => 4,
                    'replacement_driver_id' => $poolDriver->id,
                ]],
            ])->assertCreated();
        }, fn () => $this->snapshot($date, $drivers, $vehicle));

        $this->assertNotEmpty($fromApi['replacement_logs']);
        $this->assertEquals($fromPortal, $fromApi);
    }

    public function test_a_driver_already_marked_that_day_is_refused_and_nothing_is_saved(): void
    {
        $drivers = $this->regularDriversWithVehicles(2);
        $date = $this->freeDate('drivers_attendances', 'driver_id', $drivers->pluck('id')->all());

        $this->api('POST', 'driver-attendances', [
            'date' => $date,
            'rows' => [['driver_id' => $drivers[0]->id, 'status_id' => 1]],
        ])->assertCreated();

        $pretty = \Carbon\Carbon::parse($date)->format('d-M-Y');
        $this->api('POST', 'driver-attendances', [
            'date' => $date,
            'rows' => [
                ['driver_id' => $drivers[1]->id, 'status_id' => 1],
                ['driver_id' => $drivers[0]->id, 'status_id' => 2],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['rows.1.status_id' => "Attendance already marked for this driver on $pretty."]);

        // All or nothing, like the portal: the valid row was not saved either.
        $this->assertSame(0, DB::table('drivers_attendances')
            ->where('driver_id', $drivers[1]->id)->where('date', $date)->where('is_active', 1)->count());
    }

    public function test_future_dates_unknown_statuses_and_repeated_drivers_are_refused(): void
    {
        $driver = $this->regularDriversWithVehicles(1)->first();

        $this->api('POST', 'driver-attendances', [
            'date' => now()->addDay()->toDateString(),
            'rows' => [['driver_id' => $driver->id, 'status_id' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('date');

        $this->api('POST', 'driver-attendances', [
            'date' => now()->subDay()->toDateString(),
            'rows' => [['driver_id' => $driver->id, 'status_id' => 3]], // Leave: not on the sheet
        ])->assertStatus(422)->assertJsonValidationErrors('rows.0.status_id');

        $date = $this->freeDate('drivers_attendances', 'driver_id', [$driver->id]);
        $this->api('POST', 'driver-attendances', [
            'date' => $date,
            'rows' => [
                ['driver_id' => $driver->id, 'status_id' => 1],
                ['driver_id' => $driver->id, 'status_id' => 2],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('rows.1.status_id');

        $this->api('POST', 'driver-attendances', ['date' => $date, 'rows' => []])
            ->assertStatus(422)
            ->assertJsonPath('errors.rows.0', 'Please select attendance for at least one driver.');
    }

    public function test_editing_and_deleting_do_exactly_what_the_portal_does(): void
    {
        $drivers = $this->regularDriversWithVehicles(1);
        $driver = $drivers->first();
        $date = $this->freeDate('drivers_attendances', 'driver_id', [$driver->id]);

        $id = $this->api('POST', 'driver-attendances', [
            'date' => $date,
            'rows' => [['driver_id' => $driver->id, 'status_id' => 1]],
        ])->assertCreated()->json('attendance_ids.0');

        $this->api('GET', "driver-attendances/$id")->assertOk()
            ->assertJsonPath('data.status.name', 'Present')
            ->assertJsonPath('data.driver_id', $driver->id);

        $fromPortal = $this->tryAndUndo(
            fn () => $this->put("/driverAttendances/$id", ['date' => $date, 'status' => 2])->assertSessionHasNoErrors(),
            fn () => $this->snapshot($date, $drivers)
        );
        $fromApi = $this->tryAndUndo(
            fn () => $this->api('PUT', "driver-attendances/$id", ['date' => $date, 'status_id' => 2])->assertOk(),
            fn () => $this->snapshot($date, $drivers)
        );
        $this->assertSame(2, $fromApi['attendance'][0]['status']);
        $this->assertEquals($fromPortal, $fromApi);

        $fromPortal = $this->tryAndUndo(
            fn () => $this->delete("/driverAttendances/$id")->assertRedirect(),
            fn () => $this->snapshot($date, $drivers)
        );
        $fromApi = $this->tryAndUndo(
            fn () => $this->api('DELETE', "driver-attendances/$id")->assertOk(),
            fn () => $this->snapshot($date, $drivers)
        );
        $this->assertSame([], $fromApi['attendance']);
        $this->assertEquals($fromPortal, $fromApi);

        $this->api('DELETE', "driver-attendances/$id")->assertOk();
        $this->api('GET', "driver-attendances/$id")->assertNotFound();
    }

    public function test_the_monthly_pages_match_the_portal(): void
    {
        $month = now()->subMonth()->format('Y-m');

        $web = $this->get("/driverAttendances/monthly?month=$month")->assertOk();
        $api = $this->api('GET', "driver-attendances/monthly?month=$month")->assertOk();

        $expected = $web->viewData('drivers')->map(fn ($driver) => [
            'id' => $driver->id,
            'total_working_days' => (int) $driver->total_working_days,
            'total_present' => (int) $driver->total_present,
            'total_absent' => (int) $driver->total_absent,
        ])->values()->all();
        $actual = collect($api->json('drivers'))->map(fn ($driver) => collect($driver)
            ->only(['id', 'total_working_days', 'total_present', 'total_absent'])->all())->all();
        $this->assertSame($expected, $actual);

        $driverId = $web->viewData('drivers')->first()?->id;
        if (! $driverId) {
            return;
        }

        $webOne = $this->get("/driverAttendances/monthly/$driverId?month=$month")->assertOk();
        $apiOne = $this->api('GET', "driver-attendances/monthly/$driverId?month=$month")->assertOk();

        $this->assertSame($webOne->viewData('calendarRows')->values()->all(), $apiOne->json('rows'));
        $this->assertSame($webOne->viewData('presentDaysCount'), $apiOne->json('summary.present_count'));
        $this->assertSame($webOne->viewData('absentDaysCount'), $apiOne->json('summary.absent_count'));
        $this->assertSame($webOne->viewData('totalWorkingDays'), $apiOne->json('summary.total_working_days'));
    }

    // ------------------------------------------------------------------

    private function regularDriversWithVehicles(int $count)
    {
        $ids = collect($this->api('GET', 'driver-attendances/form-data')->json('drivers'))
            ->where('driver_type', 'regular')
            ->whereNotNull('vehicle_no')
            ->pluck('id');

        $drivers = Driver::whereIn('id', $ids)->whereNotNull('vehicle_id')
            ->orderBy('id')->take($count)->get();

        $this->assertCount($count, $drivers, 'Not enough drivers in the database copy.');

        return $drivers->values();
    }

    /** A vehicle with a primary driver and one available pool driver attached. */
    private function vehicleWithPoolDriver(): array
    {
        $vehicle = Vehicle::with('primaryDriver')->where('is_active', 1)
            ->whereNotNull('primary_driver_id')
            ->whereHas('primaryDriver', fn ($q) => $q->where('is_active', 1))
            ->orderBy('id')->firstOrFail();

        $poolDriver = Driver::where('driver_type', 'pool')->where('is_active', 1)->orderBy('id')->firstOrFail();
        $poolDriver->forceFill(['is_available' => 1])->save();

        DB::table('vehicle_pool_drivers')->insert([
            'vehicle_id' => $vehicle->id,
            'driver_id' => $poolDriver->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$vehicle->fresh('primaryDriver'), $poolDriver->fresh()];
    }

    /** Everything marking attendance can change, for comparing two runs. */
    private function snapshot(string $date, $drivers, ?Vehicle $vehicle = null): array
    {
        $driverIds = collect($drivers)->pluck('id')->all();
        $vehicleIds = Driver::whereIn('id', $driverIds)->pluck('vehicle_id')
            ->push($vehicle?->id)->filter()->unique()->values()->all();

        return [
            'attendance' => DB::table('drivers_attendances')
                ->where('date', $date)->where('is_active', 1)
                ->where(fn ($q) => $q->whereIn('driver_id', $driverIds)->orWhereIn('original_driver_id', $driverIds))
                ->orderBy('driver_id')
                ->get(['driver_id', 'vehicle_id', 'original_driver_id', 'replacement_driver_id', 'is_replacement', 'status'])
                ->map(fn ($row) => (array) $row)->all(),
            'drivers' => DB::table('drivers')->whereIn('id', $driverIds)->orderBy('id')
                ->get(['id', 'is_available'])->map(fn ($row) => (array) $row)->all(),
            'vehicles' => DB::table('vehicles')->whereIn('id', $vehicleIds)->orderBy('id')
                ->get(['id', 'current_driver_id'])->map(fn ($row) => (array) $row)->all(),
            'replacement_logs' => DB::table('vehicle_driver_replacement_logs')
                ->whereIn('vehicle_id', $vehicleIds)->whereDate('date', $date)->orderBy('vehicle_id')
                ->get(['vehicle_id', 'main_driver_id', 'replacement_driver_id', 'notes'])
                ->map(fn ($row) => (array) $row)->all(),
        ];
    }
}
