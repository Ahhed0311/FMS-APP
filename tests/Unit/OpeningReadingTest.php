<?php

namespace Tests\Unit;

use App\Services\VehicleMaintenanceScheduleService;
use PHPUnit\Framework\TestCase;

/**
 * Where does counting start for an item that has never been serviced?
 *
 * At the vehicle's opening reading - the first real reading the system has
 * for it. A vehicle added at 10,450 KM has run nothing yet as far as the
 * system knows: at 10,460 it has run 10 KM, and a 5,000 KM item is first due
 * at 15,450.
 *
 * Getting the opening reading wrong is the expensive mistake. Every item on
 * the vehicle that has never been serviced is counted from it, so one that is
 * too low fills the dashboard with alerts thousands of KM "overdue" for work
 * nobody skipped. These tests pin the things in real mileage entries that
 * look like a first reading and are not. The readings are the fleet's own.
 */
class OpeningReadingTest extends TestCase
{
    private VehicleMaintenanceScheduleService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new VehicleMaintenanceScheduleService();
    }

    /** The rule, in the example it was given with. */
    public function test_a_vehicle_that_joined_at_10450_is_counted_from_10450(): void
    {
        // A vehicle's first entry has no earlier day to carry a reading over
        // from, so it is stored with a previous reading of 0.
        $opening = $this->service->openingFromReadings([
            ['2026-12-01', 0, 10450],
            ['2026-12-02', 10450, 10460],
        ]);

        $this->assertSame(10450, $opening);
        $this->assertSame(15450, $this->service->nextDueFrom($opening, 5000));
    }

    /** JZ-8960: its first entry ran from 41,235 to 41,565. */
    public function test_a_recorded_previous_reading_is_where_the_first_day_started(): void
    {
        $this->assertSame(41235, $this->service->openingFromReadings([
            ['2025-09-30', 41235, 41565],
            ['2025-10-01', 41565, 41602],
        ]));
    }

    /** LE-9922: parked at 0 for two days before it was first driven. */
    public function test_a_reading_of_zero_is_not_a_reading(): void
    {
        $this->assertSame(177, $this->service->openingFromReadings([
            ['2025-09-30', 0, 0],
            ['2025-10-01', 0, 0],
            ['2025-10-02', 0, 177],
            ['2025-10-03', 177, 194],
        ]));
    }

    /**
     * AAHZ-088, as it was entered: 1 KM for five days, then its real odometer.
     * Counted from 1, its 20,000 KM items would have alerted after 1,400 KM.
     */
    public function test_a_placeholder_before_the_real_odometer_is_skipped(): void
    {
        $this->assertSame(17735, $this->service->openingFromReadings([
            ['2026-08-19', 0, 1],
            ['2026-08-20', 1, 1],
            ['2026-08-21', 1, 1],
            ['2026-08-22', 1, 1],
            ['2026-08-23', 1, 1],
            ['2026-08-24', 1, 17735],
            ['2026-08-25', 17735, 17735],
            ['2026-08-26', 17735, 17790],
        ]));
    }

    public function test_a_placeholder_previous_reading_on_the_first_entry_is_skipped(): void
    {
        $this->assertSame(17735, $this->service->openingFromReadings([
            ['2026-08-24', 1, 17735],
            ['2026-08-25', 17735, 17790],
        ]));
    }

    /** JZ-9788 holds the fleet's record: 395 KM in one day. That is driving. */
    public function test_real_driving_never_moves_it(): void
    {
        $this->assertSame(23182, $this->service->openingFromReadings([
            ['2026-02-28', 23182, 23182],
            ['2026-03-01', 23182, 23577],
            ['2026-03-02', 23577, 23960],
        ]));
    }

    public function test_the_limit_is_a_thousand_km_a_day(): void
    {
        $this->assertSame(100, $this->service->openingFromReadings([
            ['2026-01-01', 0, 100],
            ['2026-01-02', 100, 1100],
        ]));

        $this->assertSame(1101, $this->service->openingFromReadings([
            ['2026-01-01', 0, 100],
            ['2026-01-02', 100, 1101],
        ]));
    }

    /**
     * A vehicle that was away is judged by the days it was away for. 3,000 KM
     * over thirty days is 100 KM a day; the same 3,000 KM overnight is not.
     */
    public function test_a_gap_in_the_entries_is_judged_by_the_days_it_covers(): void
    {
        $this->assertSame(5000, $this->service->openingFromReadings([
            ['2026-01-01', 5000, 5040],
            ['2026-01-31', 5040, 8040],
        ]));

        $this->assertSame(8040, $this->service->openingFromReadings([
            ['2026-01-01', 5000, 5040],
            ['2026-01-02', 5040, 8040],
        ]));
    }

    /** LD-0718: 36,270 was corrected to 36,149 the next day. */
    public function test_a_small_correction_downwards_does_not_move_it(): void
    {
        $this->assertSame(27837, $this->service->openingFromReadings([
            ['2025-09-30', 27837, 27900],
            ['2026-05-09', 36200, 36270],
            ['2026-05-10', 36270, 36149],
        ]));
    }

    /** A first reading mistyped as 5,000 and corrected to 520 the next day. */
    public function test_it_is_never_above_a_later_reading(): void
    {
        $this->assertSame(520, $this->service->openingFromReadings([
            ['2026-01-01', 0, 5000],
            ['2026-01-02', 5000, 520],
            ['2026-01-03', 520, 560],
        ]));
    }

    public function test_no_reading_means_nothing_to_count_from(): void
    {
        $this->assertNull($this->service->openingFromReadings([]));
        $this->assertNull($this->service->openingFromReadings([['2026-01-01', 0, 0]]));
    }
}
