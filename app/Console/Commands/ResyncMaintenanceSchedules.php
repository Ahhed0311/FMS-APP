<?php

namespace App\Console\Commands;

use App\Models\VehicleMaintenanceConfiguration;
use App\Models\VehicleMaintenanceSchedule;
use App\Services\VehicleMaintenanceScheduleService;
use Illuminate\Console\Command;

/**
 * Bring the existing predictive schedules back in line with the configuration.
 *
 * Three faults left bad rows behind, and fixing the code does not fix the rows
 * already in the table:
 *
 *  1. An item whose reading was cleared in Vehicle Maintenance Configuration
 *     kept its schedule row and went on alerting. King Pin Greasing and Fuel
 *     Filter (Large) on the HYUNDAI PORTERs are the live example.
 *
 *  2. The next due reading was taken as the following multiple of the
 *     interval instead of a full interval later, so a service done shortly
 *     before the mark was due again almost immediately - 14,840 KM serviced,
 *     due again at 15,000. It is now the service reading plus the interval,
 *     so that becomes 19,840 - the same figure the edit screen previews.
 *
 *  3. An item that had never been serviced was counted from whatever the
 *     vehicle read on the day its row was created, not from the vehicle's
 *     first reading, so its first alert came late or not at all. JZ-8960
 *     joined at 41,235 KM and has never had its Fuel Filter (Large) changed;
 *     its row was created at 57,431, which put the 20,000 KM item at 77,431.
 *     Counted from the first reading it is due at 61,235.
 *
 * The third one adds alerts rather than removing them, so the summary also
 * says how many will appear on the dashboard.
 *
 * Run with --dry-run first to see what it would do.
 *
 *   php artisan maintenance:resync-schedules --dry-run
 *   php artisan maintenance:resync-schedules
 */
class ResyncMaintenanceSchedules extends Command
{
    /** How many example lines to print for each kind of change. */
    private const EXAMPLES = 10;

    protected $signature = 'maintenance:resync-schedules
                            {--dry-run : Show what would change without touching anything}';

    protected $description = 'Bring predictive maintenance schedules back in line with the configuration and the vehicle readings';

    public function __construct(private VehicleMaintenanceScheduleService $schedules)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('Dry run - nothing will be written.');
        }

        $alertBefore = VehicleMaintenanceConfiguration::UPCOMING_ALERT_KM;

        $configs = [];
        $mileage = [];
        $deleted = 0;
        $rebased = 0;
        $recomputed = 0;
        $unchanged = 0;
        $deletedByItem = [];
        $appearing = [];
        $clearing = 0;
        $rebasedAlerting = [];
        $rebasedQuiet = [];
        $examples = [];

        $schedules = VehicleMaintenanceSchedule::with('vehicle:id,vehicle_no,make,model,is_active')->get();

        $this->line('Checking ' . $schedules->count() . ' schedule rows...');

        foreach ($schedules as $schedule) {
            $vehicle = $schedule->vehicle;

            if (!$vehicle) {
                continue;
            }

            $key = $vehicle->make . '|' . $vehicle->model;

            if (!array_key_exists($key, $configs)) {
                $configs[$key] = VehicleMaintenanceConfiguration::forVehicle($vehicle->make, $vehicle->model);
            }

            $item = $schedule->maintenance_item;
            $interval = $configs[$key]?->intervalFor($item);

            // No active configuration, or no reading for this item.
            if ($interval === null || $interval <= 0) {
                $deleted++;
                $deletedByItem[$item] = ($deletedByItem[$item] ?? 0) + 1;

                if (!$dryRun) {
                    $schedule->delete();
                }

                continue;
            }

            $baseline = $schedule->last_service_km !== null ? (int) $schedule->last_service_km : null;
            $serviceDate = $schedule->last_service_date;
            $moved = false;

            // A row with no service date was never written by a service: it
            // still counts from whatever the vehicle read on the day the row
            // was created. Start it where the engine now starts a new row -
            // the latest service if the seeding missed one, otherwise the
            // vehicle's first reading. A row a service did write is left
            // exactly as it is.
            if ($serviceDate === null) {
                [$start, $startDate] = $this->schedules->baselineFor($vehicle->id, $item);

                if ($start !== null && ($start !== $baseline || $startDate !== null)) {
                    $baseline = $start;
                    $serviceDate = $startDate;
                    $moved = true;
                }
            }

            if ($baseline === null) {
                $unchanged++;

                continue;
            }

            $correct = $this->schedules->nextDueFrom($baseline, $interval);

            if (!$moved && (int) $schedule->next_due_km === $correct && (int) $schedule->service_interval_km === $interval) {
                $unchanged++;

                continue;
            }

            // What the change does to the alert list. Only active vehicles are
            // on it, and one with no reading cannot be anywhere near due.
            $current = null;

            if ($vehicle->is_active) {
                if (!array_key_exists($vehicle->id, $mileage)) {
                    $mileage[$vehicle->id] = $this->schedules->currentMileage($vehicle->id);
                }

                $current = $mileage[$vehicle->id];
            }

            $stage = $this->schedules->alertStage($current, $correct, $alertBefore);
            $wasAlerting = $schedule->next_due_km !== null && $this->schedules->alertStage(
                $current,
                (int) $schedule->next_due_km,
                (int) ($schedule->alert_before_km ?: $alertBefore)
            ) !== null;

            if ($stage !== null && !$wasAlerting) {
                $appearing[$item][$stage] = ($appearing[$item][$stage] ?? 0) + 1;
            } elseif ($stage === null && $wasAlerting) {
                $clearing++;
            }

            if ($moved) {
                $rebased++;

                $line = sprintf(
                    '%-10s %-24s %s %s, due %s -> %s',
                    $vehicle->vehicle_no,
                    $item,
                    $serviceDate === null ? 'first reading' : 'serviced',
                    number_format($baseline),
                    number_format((int) $schedule->next_due_km),
                    number_format($correct)
                );

                if ($stage !== null) {
                    $rebasedAlerting[] = $line . '  (now ' . number_format($current) . ' - ' . strtoupper($stage) . ')';
                } elseif (count($rebasedQuiet) < self::EXAMPLES) {
                    $rebasedQuiet[] = $line;
                }
            } else {
                $recomputed++;

                if (count($examples) < self::EXAMPLES) {
                    $examples[] = sprintf(
                        '%-10s %-24s serviced %s, due %s -> %s',
                        $vehicle->vehicle_no,
                        $item,
                        number_format($baseline),
                        number_format((int) $schedule->next_due_km),
                        number_format($correct)
                    );
                }
            }

            if (!$dryRun) {
                $schedule->update([
                    'service_interval_km' => $interval,
                    'alert_before_km' => $alertBefore,
                    'last_service_km' => $baseline,
                    'last_service_date' => $serviceDate,
                    'next_due_km' => $correct,
                ]);
            }
        }

        $this->newLine();
        $this->table(
            ['', 'rows'],
            [
                ['removed (no reading in configuration)', $deleted],
                ['never serviced - now counted from the first reading', $rebased],
                ['due reading recomputed', $recomputed],
                ['already correct', $unchanged],
            ]
        );

        if ($deletedByItem !== []) {
            arsort($deletedByItem);
            $this->line('Removed by item:');
            foreach ($deletedByItem as $item => $count) {
                $this->line('  ' . str_pad($item, 26) . $count);
            }
            $this->newLine();
        }

        $this->reportAlerts($appearing, $clearing, $dryRun);

        $this->printExamples(
            'Never serviced, now counted from the first reading (alerting ones first):',
            array_merge($rebasedAlerting, $rebasedQuiet)
        );
        $this->printExamples('Examples of the recomputed due readings:', $examples);

        if ($dryRun) {
            $this->newLine();
            $this->warn('Dry run - nothing was written. Run again without --dry-run to apply.');
        }

        return self::SUCCESS;
    }

    /**
     * Say what the run does to the dashboard, in alerts rather than rows.
     *
     * @param  array<string, array<string, int>>  $appearing  item => stage => count
     */
    private function reportAlerts(array $appearing, int $clearing, bool $dryRun): void
    {
        $due = array_sum(array_column($appearing, 'due'));
        $upcoming = array_sum(array_column($appearing, 'upcoming'));

        $this->line($dryRun ? 'Alerts on the dashboard once this is applied:' : 'Alerts on the dashboard:');
        $this->line('  appearing  ' . ($due + $upcoming) . "  ($due due, $upcoming upcoming)");
        $this->line('  clearing   ' . $clearing);

        if ($appearing === []) {
            return;
        }

        uasort($appearing, fn (array $a, array $b) => array_sum($b) <=> array_sum($a));

        $this->line('Appearing, by item:');
        foreach ($appearing as $item => $stages) {
            $this->line('  ' . str_pad($item, 26) . ($stages['due'] ?? 0) . ' due, ' . ($stages['upcoming'] ?? 0) . ' upcoming');
        }
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function printExamples(string $heading, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $this->newLine();
        $this->line($heading);

        foreach (array_slice($lines, 0, self::EXAMPLES) as $line) {
            $this->line('  ' . $line);
        }

        if (count($lines) > self::EXAMPLES) {
            $this->line('  ... and ' . (count($lines) - self::EXAMPLES) . ' more');
        }
    }
}
