<?php

namespace Tests\Unit;

use App\Services\VehicleMaintenanceScheduleService;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic behind "when is this vehicle next due?".
 *
 * The rule is one line: the service reading plus a full interval. Serviced at
 * 14,840 on a 5,000 KM interval means due at 19,840.
 *
 * Worth its own tests because getting it wrong is invisible until a client
 * notices. The original fault took the next multiple of the interval above the
 * last service reading, which meant a service done shortly before the mark was
 * due again almost at once: LE-5140 was serviced at 14,840 KM and fell due at
 * 15,000, so the alert came back 160 KM later and looked like the maintenance
 * had never been recorded.
 *
 * A later attempt rounded the result up to the next 1,000 to make the readings
 * look tidy. That is gone: it could defer a service by up to 999 KM, and it
 * disagreed with the figure the edit screen shows while the record is being
 * entered. These tests now pin the plain rule so neither idea comes back.
 */
class MaintenanceDueMileageTest extends TestCase
{
    private VehicleMaintenanceScheduleService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new VehicleMaintenanceScheduleService();
    }

    /** The three vehicles the client reported, with their real readings. */
    public function test_a_service_is_followed_by_a_full_interval(): void
    {
        // LE-5140: serviced at 14,840 on a 5,000 KM interval.
        $this->assertSame(19840, $this->service->nextDueFrom(14840, 5000));

        // LE-9924: serviced at 9,835.
        $this->assertSame(14835, $this->service->nextDueFrom(9835, 5000));

        // LF-1068: serviced at 8,401.
        $this->assertSame(13401, $this->service->nextDueFrom(8401, 5000));
    }

    /**
     * The gap is the interval - exactly. Not less, which was the original
     * fault, and not more, which rounding introduced.
     */
    public function test_the_gap_is_exactly_the_interval(): void
    {
        foreach ([500, 1500, 5000, 20000, 40000, 50000] as $interval) {
            foreach ([0, 1, 999, 1000, 8401, 9835, 14840, 27293, 123456] as $reference) {
                $this->assertSame(
                    $reference + $interval,
                    $this->service->nextDueFrom($reference, $interval),
                    "serviced at $reference on a $interval interval"
                );
            }
        }
    }

    /**
     * Nothing is added to make the reading look tidy.
     *
     * Power Steering Oil is the case that matters: a 50,000 KM item serviced
     * at 27,293 is due at 77,293. Rounding to the interval would have said
     * 100,000 (22,707 KM late) and rounding to the next 1,000 would have said
     * 78,000 (707 KM late). Both are late.
     */
    public function test_the_due_reading_is_never_padded(): void
    {
        $this->assertSame(77293, $this->service->nextDueFrom(27293, 50000));
        $this->assertSame(19840, $this->service->nextDueFrom(14840, 5000));
        $this->assertSame(13401, $this->service->nextDueFrom(8401, 5000));
    }

    /**
     * The figure here is the one the edit screen shows while the record is
     * being entered, so the two can never contradict each other.
     */
    public function test_it_matches_what_the_edit_screen_previews(): void
    {
        // "Engine Oil - next due at 19,840 KM (upcoming alert at 19,640 KM)"
        $due = $this->service->nextDueFrom(14840, 5000);

        $this->assertSame(19840, $due);
        $this->assertSame(19640, $due - 200);
    }

    /** A service on a round reading gains nothing extra either. */
    public function test_an_exact_reading_is_not_pushed_further(): void
    {
        $this->assertSame(15000, $this->service->nextDueFrom(10000, 5000));
        $this->assertSame(60000, $this->service->nextDueFrom(20000, 40000));
        $this->assertSame(5000, $this->service->nextDueFrom(0, 5000));
    }

    /** Small intervals behave the same way - no special case any more. */
    public function test_a_small_interval_behaves_the_same(): void
    {
        $this->assertSame(13116, $this->service->nextDueFrom(12616, 500));
        $this->assertSame(1100, $this->service->nextDueFrom(1000, 100));
        $this->assertSame(16340, $this->service->nextDueFrom(14840, 1500));
    }

    public function test_a_missing_interval_cannot_create_a_due_reading(): void
    {
        $this->assertSame(12616, $this->service->nextDueFrom(12616, 0));
        $this->assertSame(12616, $this->service->nextDueFrom(12616, -5000));
    }

    /** A negative reading is treated as zero rather than subtracting. */
    public function test_a_negative_reading_is_treated_as_zero(): void
    {
        $this->assertSame(5000, $this->service->nextDueFrom(-200, 5000));
    }
}
