<?php

namespace Tests\Feature\MobileApi;

use App\Models\MobileApiToken;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Station Masters only see and mark attendance for their assigned stations,
 * on the portal and through the mobile API. Runs on a MySQL copy of the
 * portal database like the other MobileApi tests; everything is rolled back.
 */
class StationAssignmentTest extends MobileApiTestCase
{
    private User $sm;

    private string $smToken;

    /** The Station Master's station, and another one. */
    private int $mine;

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();

        if (! DB::getSchemaBuilder()->hasTable('user_stations')) {
            $this->markTestSkipped('Run the user_stations migration first.');
        }

        $roleId = Role::where('slug', 'station-master')->value('id')
            ?? $this->markTestSkipped('Run create_station_master.php first.');

        // Two ordinary stations that each have active vehicles.
        $stations = DB::table('vehicles')->where('is_active', 1)
            ->where(fn ($q) => $q->where('pool_vehicle', 0)->orWhereNull('pool_vehicle'))
            ->select('station_id')->groupBy('station_id')->orderByRaw('count(*) desc')
            ->limit(2)->pluck('station_id')->map(fn ($id) => (int) $id)->all();
        [$this->mine, $this->other] = $stations;

        $this->sm = new User();
        $this->sm->forceFill([
            'serial_no' => 'TEST-SM', 'name' => 'Test Station Master', 'email' => 'sm-test@example.com',
            'password' => Hash::make('secret123'), 'is_active' => 1, 'role_id' => $roleId,
        ])->save();
        $this->sm->stations()->sync([$this->mine]);

        [, $this->smToken] = MobileApiToken::issue($this->sm, 'tests');
    }

    private function smApi(string $method, string $uri, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        $response = $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $this->smToken])
            ->json($method, '/api/v1/' . ltrim($uri, '/'), $data);

        // Later portal requests in the same test must not carry the app's headers.
        $this->flushHeaders();

        return $response;
    }

    private function vehicleIn(int $stationId, bool $pool = false): int
    {
        return (int) DB::table('vehicles')->where('is_active', 1)->where('station_id', $stationId)
            ->where('pool_vehicle', $pool ? 1 : 0)->value('id');
    }

    /** Drivers whose vehicle (or own station, for drivers without one) is in $stationId. */
    private function driverIdsIn(int $stationId): array
    {
        return DB::table('drivers')->leftJoin('vehicles', 'vehicles.id', '=', 'drivers.vehicle_id')
            ->where(function ($q) use ($stationId) {
                $q->where('vehicles.station_id', $stationId)
                    ->orWhere(fn ($own) => $own->whereNull('vehicles.station_id')->where('drivers.station_id', $stationId));
            })
            ->pluck('drivers.id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_marking_sheets_and_lists_only_show_his_stations(): void
    {
        $vehicles = collect($this->smApi('GET', 'vehicle-attendances/form-data')->assertOk()->json('vehicles'));
        $this->assertNotEmpty($vehicles);
        $this->assertSame([$this->mine], $vehicles->pluck('station_id')->unique()->values()->all());

        $stations = collect($this->smApi('GET', 'vehicle-attendances/form-data')->json('stations'));
        $this->assertSame([$this->mine], $stations->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all());

        $drivers = collect($this->smApi('GET', 'driver-attendances/form-data')->assertOk()->json('drivers'));
        $this->assertNotEmpty($drivers);
        $this->assertEmpty(array_diff($drivers->pluck('id')->all(), $this->driverIdsIn($this->mine)));
        $this->assertSame([$this->mine], $drivers->pluck('station_id')->unique()->values()->all());

        $from = now()->subMonths(2)->startOfMonth()->toDateString();
        $list = collect($this->smApi('GET', "vehicle-attendances?from_date=$from&per_page=200")->assertOk()->json('data'));
        $mineVehicles = DB::table('vehicles')->where('station_id', $this->mine)->pluck('id')->all();
        $this->assertEmpty(array_diff($list->pluck('vehicle_id')->all(), $mineVehicles));

        // Portal sheet and list too.
        $this->actingAs($this->sm);
        $sheet = $this->get('/vehicleAttendances/create')->assertOk();
        $this->assertSame([$this->mine], collect($sheet->viewData('vehicleData'))->pluck('station_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertSame([$this->mine], array_map('intval', array_keys($sheet->viewData('stations'))));
        $index = $this->get("/vehicleAttendances?from_date=$from")->assertOk();
        $this->assertEmpty(array_diff($index->viewData('vehicleAttendances')->pluck('vehicle_id')->all(), $mineVehicles));
        $driverSheet = $this->get('/driverAttendances/create')->assertOk();
        $this->assertEmpty(array_diff(collect($driverSheet->viewData('drivers'))->pluck('id')->all(), $this->driverIdsIn($this->mine)));
    }

    public function test_he_can_mark_his_own_station_but_not_another(): void
    {
        $own = $this->vehicleIn($this->mine);
        $foreign = $this->vehicleIn($this->other);
        $date = $this->freeDate('vehicles_attendances', 'vehicle_id', [$own, $foreign]);

        $this->smApi('POST', 'vehicle-attendances', ['date' => $date, 'rows' => [['vehicle_id' => $foreign, 'status_id' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors(['rows.0.vehicle_id']);
        $this->assertFalse(DB::table('vehicles_attendances')->where('vehicle_id', $foreign)->where('date', $date)->exists());

        $this->smApi('POST', 'vehicle-attendances', ['date' => $date, 'rows' => [['vehicle_id' => $own, 'status_id' => 1]]])
            ->assertSuccessful();
        $this->assertTrue(DB::table('vehicles_attendances')->where('vehicle_id', $own)->where('date', $date)->where('is_active', 1)->exists());

        // Portal form, another station's vehicle.
        $this->actingAs($this->sm);
        $this->post('/vehicleAttendances', [
            'date' => $date, 'vehicle_id' => [$foreign], 'status' => [$foreign => 1], 'pool_id' => [$foreign => null],
        ])->assertSessionHasErrors(['status.' . $foreign]);
        $this->assertFalse(DB::table('vehicles_attendances')->where('vehicle_id', $foreign)->where('date', $date)->exists());

        // Drivers.
        $ownDriver = $this->driverIdsIn($this->mine)[0];
        $foreignDriver = $this->driverIdsIn($this->other)[0];
        $this->smApi('POST', 'driver-attendances', ['date' => $date, 'rows' => [['driver_id' => $foreignDriver, 'status_id' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors(['rows.0.driver_id']);
        $this->post('/driverAttendances', ['date' => $date, 'driver_id' => [$foreignDriver], 'status' => [1]])
            ->assertSessionHasErrors(['status.0']);
        $this->assertFalse(DB::table('drivers_attendances')->where('driver_id', $foreignDriver)->where('date', $date)->exists());
    }

    public function test_replacements_must_come_from_his_stations(): void
    {
        $own = $this->vehicleIn($this->mine);
        $sharedPool = (int) DB::table('vehicles')->where('pool_vehicle', 1)->where('is_active', 1)
            ->where('station_id', '!=', $this->mine)->value('id');
        $date = $this->freeDate('vehicles_attendances', 'vehicle_id', [$own]);

        $this->smApi('POST', 'vehicle-attendances', ['date' => $date, 'rows' => [['vehicle_id' => $own, 'status_id' => 5, 'pool_id' => $sharedPool]]])
            ->assertStatus(422)->assertJsonValidationErrors(['rows.0.pool_id']);

        $ownDriver = $this->driverIdsIn($this->mine)[0];
        $foreignPool = (int) DB::table('drivers')->where('driver_type', 'pool')->where('station_id', $this->other)->value('id');
        $this->smApi('POST', 'driver-attendances', ['date' => $date, 'rows' => [['driver_id' => $ownDriver, 'status_id' => 4, 'replacement_driver_id' => $foreignPool]]])
            ->assertStatus(422)->assertJsonValidationErrors(['rows.0.replacement_driver_id']);
    }

    public function test_other_stations_records_cannot_be_opened(): void
    {
        $foreignRecord = DB::table('vehicles_attendances')->join('vehicles', 'vehicles.id', '=', 'vehicles_attendances.vehicle_id')
            ->where('vehicles.station_id', $this->other)->where('vehicles_attendances.is_active', 1)
            ->value('vehicles_attendances.id');
        $this->assertNotNull($foreignRecord);

        $this->smApi('GET', "vehicle-attendances/$foreignRecord")->assertNotFound();
        $this->smApi('DELETE', "vehicle-attendances/$foreignRecord")->assertNotFound();
        $this->smApi('GET', 'vehicle-attendances/monthly/' . $this->vehicleIn($this->other))->assertNotFound();

        $this->actingAs($this->sm);
        $this->get("/vehicleAttendances/$foreignRecord/edit")->assertNotFound();
        $this->delete("/vehicleAttendances/$foreignRecord")->assertNotFound();
        $this->post('/vehicleAttendances/destroyMultiple', ['ids' => [$foreignRecord]]);
        $this->assertSame(1, (int) DB::table('vehicles_attendances')->where('id', $foreignRecord)->value('is_active'));
        $this->get('/vehicleAttendances/monthly/' . $this->vehicleIn($this->other))->assertNotFound();
    }

    public function test_no_station_means_nothing_to_see(): void
    {
        $this->sm->stations()->sync([]);

        $this->assertEmpty($this->smApi('GET', 'vehicle-attendances/form-data')->assertOk()->json('vehicles'));
        $this->assertEmpty($this->smApi('GET', 'driver-attendances/form-data')->assertOk()->json('drivers'));

        $this->actingAs($this->sm);
        $this->get('/vehicleAttendances/create')->assertOk();
        $this->get('/driverAttendances/create')->assertOk();
        $this->get('/vehicleAttendances')->assertOk();
    }

    public function test_admin_still_sees_every_station(): void
    {
        $all = DB::table('vehicles')->where('is_active', 1)->distinct()->pluck('station_id')->filter()->count();
        $stations = collect($this->api('GET', 'vehicle-attendances/form-data')->assertOk()->json('vehicles'))->pluck('station_id')->unique();
        $this->assertGreaterThan(1, $stations->count());
        $this->assertLessThanOrEqual($all, $stations->count());
    }

    public function test_user_form_saves_stations_only_for_station_masters(): void
    {
        $roleId = (int) $this->sm->role_id;
        $designation = (int) DB::table('designation')->value('id');
        $base = [
            'full_name' => 'Form SM', 'email' => 'form-sm@example.com', 'phone' => '0300-1234567',
            'role_id' => $roleId, 'designation_id' => $designation, 'address' => 'Somewhere',
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ];

        $this->get('/users/create')->assertOk()->assertSee('station_ids[]', false);

        $this->post('/users', $base)->assertSessionHasErrors(['station_ids']);

        $this->post('/users', $base + ['station_ids' => [$this->mine, $this->other]])->assertSessionHasNoErrors();
        $user = User::where('email', 'form-sm@example.com')->firstOrFail();
        $this->assertEqualsCanonicalizing([$this->mine, $this->other], $user->stations()->pluck('stations.id')->map(fn ($id) => (int) $id)->all());

        // Changing to another role clears the stations.
        $otherRole = (int) Role::where('slug', '!=', 'station-master')->where('slug', '!=', 'admin')->value('id');
        $this->put("/users/{$user->id}", array_merge($base, ['role_id' => $otherRole, 'password' => '', 'password_confirmation' => '']))
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $user->stations()->count());
    }
}
