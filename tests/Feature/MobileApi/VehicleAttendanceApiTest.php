<?php

namespace Tests\Feature\MobileApi;

use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle Attendance through the mobile API, checked against the portal's
 * own screens. See MobileApiTestCase for how these run.
 */
class VehicleAttendanceApiTest extends MobileApiTestCase
{
    public function test_the_list_shows_the_same_records_as_the_portal(): void
    {
        $from = now()->subMonths(2)->startOfMonth()->toDateString();
        $to = now()->toDateString();

        $web = $this->get("/vehicleAttendances?from_date=$from&to_date=$to")->assertOk();
        $api = $this->api('GET', "vehicle-attendances?from_date=$from&to_date=$to&per_page=200")->assertOk();

        $this->assertSame($web->viewData('vehicleAttendances')->count(), $api->json('summary.total'));
        $this->assertSame(
            $web->viewData('vehicleAttendances')->take(200)->pluck('id')->all(),
            collect($api->json('data'))->pluck('id')->all()
        );

        $stationId = $web->viewData('vehicleAttendances')->first()?->vehicle?->station_id;
        if ($stationId) {
            $web = $this->get("/vehicleAttendances?from_date=$from&to_date=$to&station_id=$stationId")->assertOk();
            $api = $this->api('GET', "vehicle-attendances?from_date=$from&to_date=$to&station_id=$stationId")->assertOk();
            $this->assertSame($web->viewData('vehicleAttendances')->count(), $api->json('summary.total'));
        }
    }

    public function test_the_marking_sheet_lists_the_same_vehicles_and_statuses_as_the_portal(): void
    {
        $web = $this->get('/vehicleAttendances/create')->assertOk();
        $api = $this->api('GET', 'vehicle-attendances/form-data')->assertOk();

        $this->assertSame(
            collect($web->viewData('vehicleData'))->pluck('vehicle_id')->all(),
            collect($api->json('vehicles'))->pluck('id')->all()
        );

        // The sheet hides Replace from the list it is given.
        $this->assertSame(
            $web->viewData('attendanceStatus')->reject(fn ($name) => strtolower(trim($name)) === 'replace')->all(),
            collect($api->json('statuses'))->pluck('name', 'id')->all()
        );
        $this->assertSame(
            $web->viewData('poolvehicles')->pluck('id')->sort()->values()->all(),
            collect($api->json('pool_vehicles'))->pluck('id')->sort()->values()->all()
        );
    }

    public function test_marking_attendance_saves_exactly_what_the_portal_saves(): void
    {
        [$vehicles, $pool] = $this->vehiclesAndPool(3);
        $date = $this->freeDate('vehicles_attendances', 'vehicle_id', $vehicles->pluck('id')->all());

        // Present; Under maintanance with a pool vehicle; Absent with a pool
        // vehicle, which the portal drops because Absent takes none.
        $rows = [
            [$vehicles[0]->id, 1, null],
            [$vehicles[1]->id, 5, $pool[0]->id],
            [$vehicles[2]->id, 2, $pool[1]->id],
        ];

        $fromPortal = $this->tryAndUndo(function () use ($rows, $date) {
            $this->post('/vehicleAttendances', [
                'date' => $date,
                'vehicle_id' => array_column($rows, 0),
                'status' => array_combine(array_column($rows, 0), array_column($rows, 1)),
                'pool_id' => array_combine(array_column($rows, 0), array_column($rows, 2)),
            ])->assertSessionHasNoErrors()->assertRedirect();
        }, fn () => $this->snapshot($date, $vehicles));

        $fromApi = $this->tryAndUndo(function () use ($rows, $date) {
            $this->api('POST', 'vehicle-attendances', [
                'date' => $date,
                'rows' => array_map(fn ($row) => [
                    'vehicle_id' => $row[0], 'status_id' => $row[1], 'pool_id' => $row[2],
                ], $rows),
            ])->assertCreated()->assertJson(['saved' => 3]);
        }, fn () => $this->snapshot($date, $vehicles));

        $this->assertCount(3, $fromApi);
        $this->assertNull($fromApi[2]['pool_id']);
        $this->assertSame($pool[0]->id, (int) $fromApi[1]['pool_id']);
        $this->assertEquals($fromPortal, $fromApi);
    }

    public function test_bad_rows_are_refused_and_nothing_is_saved(): void
    {
        [$vehicles, $pool] = $this->vehiclesAndPool(2);
        $date = $this->freeDate('vehicles_attendances', 'vehicle_id', $vehicles->pluck('id')->all());

        // One pool vehicle cannot stand in for two vehicles.
        $this->api('POST', 'vehicle-attendances', [
            'date' => $date,
            'rows' => [
                ['vehicle_id' => $vehicles[0]->id, 'status_id' => 5, 'pool_id' => $pool[0]->id],
                ['vehicle_id' => $vehicles[1]->id, 'status_id' => 6, 'pool_id' => $pool[0]->id],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'rows.1.pool_id' => 'This pool vehicle is already assigned to another vehicle!',
        ]);

        // Leave is never offered for vehicles.
        $this->api('POST', 'vehicle-attendances', [
            'date' => $date,
            'rows' => [['vehicle_id' => $vehicles[0]->id, 'status_id' => 3]],
        ])->assertStatus(422)->assertJsonValidationErrors(['rows.0.status_id' => 'Invalid attendance status selected.']);

        $this->api('POST', 'vehicle-attendances', [
            'date' => now()->addDay()->toDateString(),
            'rows' => [['vehicle_id' => $vehicles[0]->id, 'status_id' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('date');

        $this->assertSame([], $this->snapshot($date, $vehicles));

        $this->api('POST', 'vehicle-attendances', [
            'date' => $date,
            'rows' => [['vehicle_id' => $vehicles[0]->id, 'status_id' => 1]],
        ])->assertCreated();

        $pretty = \Carbon\Carbon::parse($date)->format('d-M-Y');
        $this->api('POST', 'vehicle-attendances', [
            'date' => $date,
            'rows' => [['vehicle_id' => $vehicles[0]->id, 'status_id' => 2]],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'rows.0.status_id' => "Attendance already marked for this vehicle on $pretty.",
        ]);
    }

    public function test_editing_and_deleting_do_exactly_what_the_portal_does(): void
    {
        [$vehicles, $pool] = $this->vehiclesAndPool(1);
        $date = $this->freeDate('vehicles_attendances', 'vehicle_id', $vehicles->pluck('id')->all());

        $id = $this->api('POST', 'vehicle-attendances', [
            'date' => $date,
            'rows' => [['vehicle_id' => $vehicles[0]->id, 'status_id' => 1]],
        ])->assertCreated()->json('attendance_ids.0');

        $this->api('GET', "vehicle-attendances/$id")->assertOk()
            ->assertJsonPath('data.status.name', 'Present')
            ->assertJsonPath('data.vehicle_id', $vehicles[0]->id);

        $change = ['date' => $date, 'status' => 6, 'pool_id' => $pool[0]->id];
        $fromPortal = $this->tryAndUndo(
            fn () => $this->put("/vehicleAttendances/$id", $change)->assertSessionHasNoErrors(),
            fn () => $this->snapshot($date, $vehicles)
        );
        $fromApi = $this->tryAndUndo(
            fn () => $this->api('PUT', "vehicle-attendances/$id", ['date' => $date, 'status_id' => 6, 'pool_id' => $pool[0]->id])->assertOk(),
            fn () => $this->snapshot($date, $vehicles)
        );
        $this->assertSame(6, (int) $fromApi[0]['status']);
        $this->assertEquals($fromPortal, $fromApi);

        $fromPortal = $this->tryAndUndo(
            fn () => $this->delete("/vehicleAttendances/$id")->assertRedirect(),
            fn () => $this->snapshot($date, $vehicles)
        );
        $fromApi = $this->tryAndUndo(
            fn () => $this->api('DELETE', "vehicle-attendances/$id")->assertOk(),
            fn () => $this->snapshot($date, $vehicles)
        );
        $this->assertSame([], $fromApi);
        $this->assertEquals($fromPortal, $fromApi);
    }

    public function test_the_monthly_pages_match_the_portal(): void
    {
        $month = now()->subMonth()->format('Y-m');

        $web = $this->get("/vehicleAttendances/monthly?month=$month")->assertOk();
        $api = $this->api('GET', "vehicle-attendances/monthly?month=$month")->assertOk();

        $expected = $web->viewData('vehicles')->map(fn ($vehicle) => [
            'id' => $vehicle->id,
            'total_working_days' => (int) $vehicle->total_working_days,
            'total_present' => (int) $vehicle->total_present,
            'total_absent' => (int) $vehicle->total_absent,
        ])->values()->all();
        $actual = collect($api->json('vehicles'))->map(fn ($vehicle) => collect($vehicle)
            ->only(['id', 'total_working_days', 'total_present', 'total_absent'])->all())->all();
        $this->assertSame($expected, $actual);

        $vehicleId = $web->viewData('vehicles')->first()?->id;
        if (! $vehicleId) {
            return;
        }

        $webOne = $this->get("/vehicleAttendances/monthly/$vehicleId?month=$month")->assertOk();
        $apiOne = $this->api('GET', "vehicle-attendances/monthly/$vehicleId?month=$month")->assertOk();

        $this->assertSame($webOne->viewData('calendarRows')->values()->all(), $apiOne->json('rows'));
        $this->assertSame($webOne->viewData('presentDaysCount'), $apiOne->json('summary.present_count'));
        $this->assertSame($webOne->viewData('absentDaysCount'), $apiOne->json('summary.absent_count'));
        $this->assertSame($webOne->viewData('totalWorkingDays'), $apiOne->json('summary.total_working_days'));
    }

    // ------------------------------------------------------------------

    private function vehiclesAndPool(int $count): array
    {
        $vehicles = Vehicle::where('is_active', 1)->where('pool_vehicle', 0)->orderBy('id')->take($count)->get()->values();
        $pool = Vehicle::where('is_active', 1)->where('pool_vehicle', 1)->orderBy('id')->take(2)->get()->values();

        $this->assertCount($count, $vehicles, 'Not enough vehicles in the database copy.');
        $this->assertCount(2, $pool, 'Not enough pool vehicles in the database copy.');

        return [$vehicles, $pool];
    }

    private function snapshot(string $date, $vehicles): array
    {
        return DB::table('vehicles_attendances')
            ->where('date', $date)->where('is_active', 1)
            ->whereIn('vehicle_id', collect($vehicles)->pluck('id'))
            ->orderBy('vehicle_id')
            ->get(['vehicle_id', 'status', 'pool_id'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }
}
