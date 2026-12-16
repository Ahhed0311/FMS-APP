<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Models\VehicleMaintenanceSchedule;
use App\Services\VehicleMaintenanceScheduleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The first alert for an item that has never been serviced.
 *
 * The client's question was "why is Fuel Filter (Large) not showing?" on
 * vehicles that had run well past its interval without it ever being changed.
 * The item was being counted from the reading on the day its row was created
 * instead of from the vehicle's first reading, so the first alert came late
 * or never. These tests walk the real cases through the engine end to end:
 * readings in, alerts out.
 *
 * The tables are built here by hand, with only the columns the engine
 * touches - the project's older tables have no migrations to build them from.
 */
class FirstServiceAlertTest extends TestCase
{
    private VehicleMaintenanceScheduleService $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();

        $this->engine = new VehicleMaintenanceScheduleService();
    }

    /** The rule exactly as it was described: joined at 10,450, due at 15,450. */
    public function test_a_vehicle_that_joined_at_10450_is_first_due_at_15450(): void
    {
        $this->configure(['air_filter' => 5000]);
        $vehicle = $this->vehicle('NEW-1');

        $this->reading($vehicle, '2026-12-01', 0, 10450);
        $this->assertSame([], $this->alerts($vehicle));

        $row = $this->row($vehicle, 'Air Filter');
        $this->assertSame(10450, (int) $row->last_service_km);
        $this->assertSame(15450, (int) $row->next_due_km);
        $this->assertNull($row->last_service_date);

        // Ten kilometres on, it has run ten kilometres.
        $this->reading($vehicle, '2026-12-02', 10450, 10460);
        $this->assertSame([], $this->alerts($vehicle));

        $this->reading($vehicle, '2027-03-01', 15200, 15249);
        $this->assertSame([], $this->alerts($vehicle));

        $this->reading($vehicle, '2027-03-02', 15249, 15250);
        $this->assertEquals(['Air Filter' => ['upcoming', 15450]], $this->alerts($vehicle));

        $this->reading($vehicle, '2027-03-05', 15250, 15449);
        $this->assertEquals(['Air Filter' => ['upcoming', 15450]], $this->alerts($vehicle));

        $this->reading($vehicle, '2027-03-06', 15449, 15450);
        $this->assertEquals(['Air Filter' => ['due', 15450]], $this->alerts($vehicle));
    }

    /**
     * JZ-8960. It joined at 41,235 and was at 57,431 on the day monitoring
     * began. Counting from that day put the item at 77,431; it is due 20,000
     * KM after the vehicle joined, which is 61,235.
     */
    public function test_counting_starts_at_the_first_reading_however_late_monitoring_starts(): void
    {
        $vehicle = $this->vehicle('JZ-8960');
        $this->reading($vehicle, '2025-09-30', 41235, 41565);
        $this->reading($vehicle, '2026-08-06', 57400, 57431);

        $this->configure(['fuel_filter_large' => 20000]);
        $this->assertSame([], $this->alerts($vehicle));
        $this->assertSame(61235, (int) $this->row($vehicle, 'Fuel Filter (Large)')->next_due_km);

        $this->reading($vehicle, '2026-11-25', 63500, 63581);
        $this->assertEquals(['Fuel Filter (Large)' => ['due', 61235]], $this->alerts($vehicle));
    }

    /**
     * LF-1072: "why not air filter, fuel filter showing?" Only the oil and its
     * filter were ever changed. Those two continue from that service; the two
     * nobody has touched are counted from the day the vehicle arrived.
     */
    public function test_a_serviced_item_counts_from_its_service_and_the_rest_from_the_first_reading(): void
    {
        $items = ['engine_oil' => 5000, 'oil_filter' => 5000, 'air_filter' => 5000, 'fuel_filter_small' => 5000];
        $this->configure($items, 'HYUNDAI PORTER', 2025);
        $vehicle = $this->vehicle('LF-1072', 'HYUNDAI PORTER', 2025);

        $this->reading($vehicle, '2025-12-10', 5, 5);
        $this->reading($vehicle, '2026-04-25', 3050, 3085);
        $this->serviced($vehicle, '2026-04-25', 3085, ['Engine Oil', 'Oil Filter']);
        $this->reading($vehicle, '2026-11-28', 8300, 8332);

        $this->assertEquals([
            'Engine Oil' => ['due', 8085],
            'Oil Filter' => ['due', 8085],
            'Air Filter' => ['due', 5005],
            'Fuel Filter (Small)' => ['due', 5005],
        ], $this->alerts($vehicle));
    }

    /**
     * AAHZ-088 was entered at 1 KM for five days before its real odometer was
     * typed in. Counted from 1, a 20,000 KM item alerts at 19,801 - after the
     * vehicle has really run about 2,000 KM here.
     */
    public function test_a_placeholder_reading_does_not_bring_the_first_alert_forward(): void
    {
        $this->configure(['wheel_bearing_greasing' => 20000]);
        $vehicle = $this->vehicle('AAHZ-088');

        foreach (['2026-08-19', '2026-08-20', '2026-08-21', '2026-08-22', '2026-08-23'] as $day) {
            $this->reading($vehicle, $day, 1, 1);
        }
        $this->reading($vehicle, '2026-08-24', 1, 17735);
        $this->reading($vehicle, '2026-11-20', 19850, 19900);

        $this->assertSame([], $this->alerts($vehicle));
        $this->assertSame(37735, (int) $this->row($vehicle, 'Wheel Bearing Greasing')->next_due_km);
    }

    public function test_a_vehicle_with_no_reading_is_not_monitored_until_it_has_one(): void
    {
        $this->configure(['air_filter' => 5000]);
        $vehicle = $this->vehicle('NEW-2');

        $this->assertSame([], $this->alerts($vehicle));
        $this->assertSame(0, VehicleMaintenanceSchedule::count());

        $this->reading($vehicle, '2026-12-01', 0, 320);

        $this->assertSame([], $this->alerts($vehicle));
        $this->assertSame(5320, (int) $this->row($vehicle, 'Air Filter')->next_due_km);
    }

    /**
     * The rows already in the table were seeded the old way, and the engine
     * keeps a row's baseline once it has one - so the resync has to move them.
     */
    public function test_the_resync_moves_a_never_serviced_row_to_the_first_reading(): void
    {
        $this->configure(['engine_oil' => 5000, 'fuel_filter_large' => 20000]);
        $vehicle = $this->vehicle('JZ-8960');
        $this->reading($vehicle, '2025-09-30', 41235, 41565);
        $this->reading($vehicle, '2026-08-29', 58700, 58776);
        $this->serviced($vehicle, '2026-08-29', 58776, ['Engine Oil']);
        $this->reading($vehicle, '2026-11-25', 63500, 63581);
        $this->seededTheOldWay($vehicle, 'Fuel Filter (Large)', 20000, 57431);

        $this->artisan('maintenance:resync-schedules', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(77431, (int) $this->row($vehicle, 'Fuel Filter (Large)')->next_due_km, 'a dry run writes nothing');

        $this->artisan('maintenance:resync-schedules')->assertSuccessful();

        $filter = $this->row($vehicle, 'Fuel Filter (Large)');
        $this->assertSame(41235, (int) $filter->last_service_km);
        $this->assertSame(61235, (int) $filter->next_due_km);
        $this->assertNull($filter->last_service_date);

        // The item a service wrote is exactly where the service left it.
        $oil = $this->row($vehicle, 'Engine Oil');
        $this->assertSame(58776, (int) $oil->last_service_km);
        $this->assertSame(63776, (int) $oil->next_due_km);
        $this->assertSame('2026-08-29', $oil->last_service_date->toDateString());

        // A second run finds nothing left to do.
        $before = VehicleMaintenanceSchedule::orderBy('id')->get()->toArray();
        $this->artisan('maintenance:resync-schedules')->assertSuccessful();
        $this->assertSame($before, VehicleMaintenanceSchedule::orderBy('id')->get()->toArray());

        $this->assertEquals([
            'Fuel Filter (Large)' => ['due', 61235],
            'Engine Oil' => ['upcoming', 63776],
        ], $this->alerts($vehicle));
    }

    /** A service the old seeding overlooked wins over the first reading. */
    public function test_the_resync_prefers_a_recorded_service_to_the_first_reading(): void
    {
        $this->configure(['fuel_filter_large' => 20000]);
        $vehicle = $this->vehicle('JZ-8960');
        $this->reading($vehicle, '2025-09-30', 41235, 41565);
        $this->reading($vehicle, '2026-03-10', 49950, 50000);
        $this->predictiveRecord($vehicle, '2026-03-10', 50000, ['Fuel Filter (Large)']);
        $this->seededTheOldWay($vehicle, 'Fuel Filter (Large)', 20000, 57431);

        $this->artisan('maintenance:resync-schedules')->assertSuccessful();

        $row = $this->row($vehicle, 'Fuel Filter (Large)');
        $this->assertSame(50000, (int) $row->last_service_km);
        $this->assertSame(70000, (int) $row->next_due_km);
        $this->assertSame('2026-03-10', $row->last_service_date->toDateString());
    }

    private function vehicle(string $number, string $make = 'MASTER FOTON', int $model = 2023): Vehicle
    {
        $id = DB::table('vehicles')->insertGetId(['vehicle_no' => $number, 'make' => $make, 'model' => $model, 'is_active' => 1]);

        return Vehicle::findOrFail($id);
    }

    private function reading(Vehicle $vehicle, string $date, int $previous, int $current): void
    {
        DB::table('daily_mileage_report')->insert([
            'vehicle_id' => $vehicle->id,
            'report_date' => $date,
            'previous_km' => $previous,
            'current_km' => $current,
            'mileage' => $current - $previous,
            'is_active' => 1,
        ]);
    }

    /** @param  array<string, int>  $intervals  configuration column => KM */
    private function configure(array $intervals, string $make = 'MASTER FOTON', int $model = 2023): void
    {
        DB::table('vehicle_maintenance_configurations')->insert(['make' => $make, 'model' => $model, 'is_active' => 1] + $intervals);
    }

    /** A predictive maintenance record, saved the way the form saves it. */
    private function serviced(Vehicle $vehicle, string $date, int $odometer, array $items): void
    {
        $this->engine->recordMaintenance($this->predictiveRecord($vehicle, $date, $odometer, $items));
    }

    private function predictiveRecord(Vehicle $vehicle, string $date, int $odometer, array $items): VehicleMaintenance
    {
        $id = DB::table('vehicle_maintenances')->insertGetId([
            'vehicle_id' => $vehicle->id,
            'vehicle_make' => $vehicle->make,
            'model' => $vehicle->model,
            'odometer_reading' => $odometer,
            'service_date' => $date,
            'maintenance_type' => 'predictive',
            'is_active' => 1,
        ]);

        foreach ($items as $name) {
            $workDone = DB::table('vehicle_maintenance_work_dones')->where('name', $name)->value('id')
                ?? DB::table('vehicle_maintenance_work_dones')->insertGetId(['name' => $name, 'is_active' => 1]);

            DB::table('vehicle_maintenance_work_done_items')->insert(['vehicle_maintenance_id' => $id, 'work_done_id' => $workDone]);
        }

        return VehicleMaintenance::findOrFail($id);
    }

    /** A schedule row counted from the reading on the day it was created. */
    private function seededTheOldWay(Vehicle $vehicle, string $item, int $interval, int $readingThatDay): void
    {
        VehicleMaintenanceSchedule::create([
            'vehicle_id' => $vehicle->id,
            'maintenance_item' => $item,
            'service_interval_km' => $interval,
            'alert_before_km' => 200,
            'last_service_km' => $readingThatDay,
            'last_service_date' => null,
            'next_due_km' => $readingThatDay + $interval,
        ]);
    }

    private function row(Vehicle $vehicle, string $item): VehicleMaintenanceSchedule
    {
        return VehicleMaintenanceSchedule::where('vehicle_id', $vehicle->id)->where('maintenance_item', $item)->firstOrFail();
    }

    /** @return array<string, array{0: string, 1: int}>  item => [stage, due KM] */
    private function alerts(Vehicle $vehicle): array
    {
        return $this->engine->dashboardAlerts(['vehicle_id' => $vehicle->id])
            ->mapWithKeys(fn (array $alert) => [$alert['item'] => [$alert['stage'], (int) $alert['due_km']]])
            ->all();
    }

    private function createTables(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('vehicle_no');
            $table->string('make');
            $table->integer('model');
            $table->integer('is_active')->default(1);
            $table->timestamps();
        });

        Schema::create('daily_mileage_report', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_id');
            $table->date('report_date');
            $table->bigInteger('mileage');
            $table->bigInteger('previous_km');
            $table->bigInteger('current_km');
            $table->integer('is_active')->default(1);
            $table->timestamps();
        });

        Schema::create('vehicle_maintenance_configurations', function (Blueprint $table) {
            $table->id();
            $table->string('make');
            $table->string('model');
            foreach (\App\Models\VehicleMaintenanceConfiguration::ITEMS as $column) {
                $table->unsignedInteger($column)->nullable();
            }
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('vehicle_maintenance_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_id');
            $table->string('maintenance_item');
            $table->unsignedInteger('service_interval_km');
            $table->unsignedInteger('alert_before_km')->default(500);
            $table->unsignedInteger('last_service_km')->nullable();
            $table->unsignedInteger('next_due_km')->nullable();
            $table->date('last_service_date')->nullable();
            $table->timestamp('last_alerted_at')->nullable();
            $table->timestamps();
            $table->unique(['vehicle_id', 'maintenance_item']);
        });

        Schema::create('vehicle_maintenances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_id');
            $table->string('vehicle_make')->nullable();
            $table->string('model');
            $table->bigInteger('odometer_reading');
            $table->string('service_date');
            $table->string('maintenance_type')->nullable();
            $table->unsignedBigInteger('work_done_id')->nullable();
            $table->integer('is_active')->default(1);
            $table->timestamps();
        });

        Schema::create('vehicle_maintenance_work_dones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('vehicle_maintenance_work_done_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_maintenance_id');
            $table->unsignedBigInteger('work_done_id');
            $table->timestamps();
        });
    }
}
