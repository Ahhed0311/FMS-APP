<?php

namespace App\Services;

use App\Models\DailyMileageReport;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Models\VehicleMaintenanceConfiguration;
use App\Models\VehicleMaintenanceSchedule;
use Illuminate\Support\Collection;

/**
 * Predictive Maintenance engine.
 *
 * Drives the per-vehicle maintenance "schedule" baselines from the
 * Vehicle Maintenance Configuration (interval per make + model + predefined
 * item) and computes the Upcoming / Due alerts shown on the dashboard.
 *
 *   Due Mileage      = last service mileage + configured interval
 *   Upcoming Mileage = Due Mileage - 200 KM
 *
 * An item that has never been serviced is counted from the vehicle's opening
 * reading - the first reading the system recorded for it - so it still falls
 * due once the vehicle has run a full interval here. An item with history
 * always continues from its latest completed predictive maintenance.
 */
class VehicleMaintenanceScheduleService
{
    /**
     * More driving than this in a day is not driving - the earlier reading was
     * a placeholder. The fleet's own record is 395 KM in a day, out of some
     * 70,000 entries, so there is a wide margin on both sides.
     */
    public const IMPLAUSIBLE_KM_PER_DAY = 1000;

    /**
     * Opening readings already looked up, by vehicle id.
     *
     * A vehicle's first reading does not change once it has one, and every
     * lookup scans the mileage table, so each is fetched once.
     *
     * @var array<int, int>
     */
    private array $openingMileage = [];

    /**
     * Predefined predictive maintenance item names.
     *
     * @return array<int, string>
     */
    public function predefinedItems(): array
    {
        return VehicleMaintenanceConfiguration::itemNames();
    }

    /**
     * Agla due reading: service ki reading plus poora interval. Bas.
     *
     * 14,840 par service hui aur interval 5,000 hai to agla due 19,840 — na
     * ek KM pehle, na ek KM baad.
     *
     * Pehle yahan interval ka agla multiple liya jata tha, aur wahi client ki
     * shikayat ki jar thi: 14,840 par service hone ke baad agla due 15,000 ban
     * jata tha, yani 160 KM baad hi alert dobara aa jata. "Maintenance kar di,
     * alert phir bhi aa raha hai" — yeh wahi masla tha.
     *
     * Us ke baad maine kuch arsa reading ko agle 1,000 par gol kiya, taake
     * numbers saaf dikhein (19,840 → 20,000). Woh hata diya gaya hai. Gol
     * karne se service 999 KM tak der ho sakti thi, aur edit screen par jo
     * reading dikhti hai us se bhi farq aa jata tha. Saaf dikhna us ke qabil
     * nahi.
     *
     * Jo reading yahan se nikalti hai, wahi edit screen ke "Predictive
     * Maintenance Schedule" panel mein dikhti hai. Dono ko hamesha barabar
     * rehna chahiye.
     */
    public function nextDueFrom(int $reference, int $interval): int
    {
        if ($interval <= 0) {
            return $reference;
        }

        return max(0, $reference) + $interval;
    }

    /**
     * Latest recorded mileage (KM) for a vehicle, or null when unknown.
     */
    public function currentMileage(int $vehicleId): ?int
    {
        $value = DailyMileageReport::where('vehicle_id', $vehicleId)
            ->where('is_active', 1)
            ->orderByDesc('report_date')
            ->orderByDesc('id')
            ->value('current_km');

        return $value !== null ? (int) $value : null;
    }

    /**
     * The vehicle's opening reading: where its recorded history starts, or
     * null when it has no reading yet.
     *
     * This is where counting starts for an item that has never been serviced.
     * A vehicle that joined at 10,450 KM has, as far as the system knows, run
     * nothing yet - at 10,460 it has run 10 KM, and a 5,000 KM item first
     * falls due at 15,450.
     */
    public function openingMileage(int $vehicleId): ?int
    {
        if (isset($this->openingMileage[$vehicleId])) {
            return $this->openingMileage[$vehicleId];
        }

        $readings = DailyMileageReport::where('vehicle_id', $vehicleId)
            ->where('is_active', 1)
            ->where('current_km', '>', 0)
            ->orderBy('report_date')
            ->orderBy('id')
            ->get(['report_date', 'previous_km', 'current_km'])
            ->map(fn ($row) => [(string) $row->report_date, (int) $row->previous_km, (int) $row->current_km])
            ->all();

        $opening = $this->openingFromReadings($readings);

        if ($opening !== null) {
            // A missing one is not remembered - the first reading may be
            // entered at any moment.
            $this->openingMileage[$vehicleId] = $opening;
        }

        return $opening;
    }

    /**
     * Find the opening reading in a vehicle's mileage entries, oldest first.
     *
     * It is the first real reading, and three things in the data are not one:
     *
     *  - A reading of 0. That is what gets typed for a vehicle that is parked
     *    and has no reading yet.
     *
     *  - The previous reading on the very first entry, when it is 0. There was
     *    no earlier day to carry a reading over from. Trusting it would say a
     *    vehicle that joined at 10,450 KM had already run 10,450 KM here, and
     *    every item on it would fall due at once.
     *
     *  - A placeholder. AAHZ-088 was entered at 1 KM for five days before its
     *    real odometer, 17,735, was typed in. Nothing drives 17,734 KM in a
     *    day, so its history really starts at 17,735. Any jump beyond
     *    IMPLAUSIBLE_KM_PER_DAY moves the start to the reading after it.
     *
     * A reading that later drops below the start pulls the start down with
     * it, so the start is never above a reading the vehicle is known to have
     * had.
     *
     * @param  array<int, array{0: string, 1: int, 2: int}>  $readings  [date, previous KM, current KM]
     */
    public function openingFromReadings(array $readings): ?int
    {
        $opening = null;
        $last = 0;
        $lastTime = 0;

        foreach ($readings as [$date, $previous, $current]) {
            if ($current <= 0) {
                continue;
            }

            $time = (int) strtotime($date);

            if ($opening === null) {
                $opening = $previous > 0 ? $previous : $current;
                $last = $opening;
                $lastTime = $time;
            }

            $days = max(1, (int) round(($time - $lastTime) / 86400));

            if ($current - $last > self::IMPLAUSIBLE_KM_PER_DAY * $days || $current < $opening) {
                $opening = $current;
            }

            $last = $current;
            $lastTime = $time;
        }

        return $opening;
    }

    /**
     * Ensure a schedule (baseline) row exists for every predefined item that
     * has a configured interval for this vehicle's make + model.
     *
     * A new row is seeded only once — from the latest completed predictive
     * maintenance if one exists, otherwise from the vehicle's opening reading.
     * Existing rows keep their baseline; only the interval / due mileage are
     * refreshed when the configuration changes.
     */
    public function syncVehicle(Vehicle $vehicle): void
    {
        $config = VehicleMaintenanceConfiguration::forVehicle($vehicle->make, $vehicle->model);

        if (!$config) {
            // The configuration was switched off. Monitoring stops with it, so
            // the rows go too - otherwise they keep alerting for a make+model
            // nobody is tracking any more.
            $this->forgetItems($vehicle->id, VehicleMaintenanceConfiguration::itemNames());

            return;
        }

        $existing = VehicleMaintenanceSchedule::where('vehicle_id', $vehicle->id)
            ->get()
            ->keyBy('maintenance_item');

        $unconfigured = [];

        foreach (VehicleMaintenanceConfiguration::itemNames() as $item) {
            $interval = $config->intervalFor($item);

            if ($interval === null || $interval <= 0) {
                // No reading means this item is not serviced on this make and
                // model at all. Skipping was not enough: a row created while
                // the reading existed stayed behind and went on alerting.
                //
                // Only worth a delete when there is actually a row to delete -
                // this runs for every monitored vehicle each time the alert
                // list is opened.
                if ($existing->has($item)) {
                    $unconfigured[] = $item;
                }

                continue;
            }

            $schedule = $existing->get($item);

            if ($schedule) {
                // Keep the baseline; refresh interval + due if the config changed.
                if ((int) $schedule->service_interval_km !== $interval && $schedule->last_service_km !== null) {
                    $schedule->update([
                        'service_interval_km' => $interval,
                        'alert_before_km'     => VehicleMaintenanceConfiguration::UPCOMING_ALERT_KM,
                        'next_due_km'         => $this->nextDueFrom((int) $schedule->last_service_km, $interval),
                    ]);
                }
                continue;
            }

            [$baseline, $lastDate] = $this->baselineFor($vehicle->id, $item);

            if ($baseline === null) {
                continue; // no basis to start monitoring yet
            }

            VehicleMaintenanceSchedule::create([
                'vehicle_id'          => $vehicle->id,
                'maintenance_item'    => $item,
                'service_interval_km' => $interval,
                'alert_before_km'     => VehicleMaintenanceConfiguration::UPCOMING_ALERT_KM,
                'last_service_km'     => $baseline,
                'last_service_date'   => $lastDate,
                'next_due_km'         => $this->nextDueFrom($baseline, $interval),
                'last_alerted_at'     => null,
            ]);
        }

        $this->forgetItems($vehicle->id, $unconfigured);
    }

    /**
     * Drop the schedule rows for items this vehicle is no longer serviced on.
     *
     * @param  array<int, string>  $items
     */
    private function forgetItems(int $vehicleId, array $items): void
    {
        if ($items === []) {
            return;
        }

        VehicleMaintenanceSchedule::where('vehicle_id', $vehicleId)
            ->whereIn('maintenance_item', $items)
            ->delete();
    }

    /**
     * Seed schedules for every active vehicle whose make + model matches the
     * given configuration. Called when a configuration is created or updated.
     */
    public function syncConfiguration(VehicleMaintenanceConfiguration $config): void
    {
        Vehicle::where('is_active', 1)
            ->where('make', $config->make)
            ->where('model', $config->model)
            ->get()
            ->each(fn (Vehicle $vehicle) => $this->syncVehicle($vehicle));
    }

    /**
     * Advance the predictive schedule after a maintenance record is saved.
     *
     * Only predefined items that are configured for the vehicle's make + model
     * are tracked; custom "one-time" work-done items are ignored (no alerts).
     *
     * @return array<int, array{item: string, interval: int, next_due: int}>
     *         Summary used to build the "next maintenance due at X KM" message.
     */
    public function recordMaintenance(VehicleMaintenance $maintenance): array
    {
        if ($maintenance->maintenance_type !== 'predictive') {
            return [];
        }

        $config = VehicleMaintenanceConfiguration::forVehicle($maintenance->vehicle_make, $maintenance->model);

        if (!$config) {
            return [];
        }

        $maintenance->loadMissing('workDones');

        $baseline = (int) $maintenance->odometer_reading;
        $summary = [];

        foreach ($maintenance->workDoneNames() as $name) {
            $item = trim((string) $name);

            if (!VehicleMaintenanceConfiguration::isPredictiveItem($item)) {
                continue; // one-time maintenance — no schedule, no alert
            }

            $interval = $config->intervalFor($item);

            if ($interval === null || $interval <= 0) {
                continue; // item not configured for this make/model
            }

            $nextDue = $this->nextDueFrom($baseline, $interval);

            VehicleMaintenanceSchedule::updateOrCreate(
                [
                    'vehicle_id'       => $maintenance->vehicle_id,
                    'maintenance_item' => $item,
                ],
                [
                    'service_interval_km' => $interval,
                    'alert_before_km'     => VehicleMaintenanceConfiguration::UPCOMING_ALERT_KM,
                    'last_service_km'     => $baseline,
                    'last_service_date'   => $maintenance->service_date,
                    'next_due_km'         => $nextDue,
                    'last_alerted_at'     => null,
                ]
            );

            $summary[] = [
                'item'     => $item,
                'interval' => $interval,
                'next_due' => $nextDue,
            ];
        }

        return $summary;
    }

    /**
     * Compute the live Upcoming / Due predictive maintenance alerts.
     *
     * @param  array{vehicle_id?: int|string, title?: string}  $filters
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function dashboardAlerts(array $filters = []): Collection
    {
        // Make sure baselines exist for every monitored vehicle so a vehicle
        // starts being monitored the moment its configuration is in place.
        $this->syncMonitoredVehicles();

        $schedules = VehicleMaintenanceSchedule::with(['vehicle:id,vehicle_no,is_active,make,model'])
            ->whereHas('vehicle', fn ($q) => $q->where('is_active', 1))
            ->get();

        $mileageMap = [];
        $configMap = [];
        $alerts = collect();

        foreach ($schedules as $schedule) {
            $vehicle = $schedule->vehicle;

            if (!$vehicle || $schedule->next_due_km === null) {
                continue;
            }

            // The configuration has the final say, every time.
            //
            // A schedule row outlives the setting that created it: clear an
            // item's reading in Vehicle Maintenance Configuration, or switch
            // the whole configuration off, and the row stays behind and keeps
            // alerting. That is where the King Pin Greasing and Fuel Filter
            // (Large) alerts on the HYUNDAI PORTERs came from - the client is
            // right that an item with no reading should not be alerted on at
            // all. Checking here means a reading cleared in the morning stops
            // alerting the same moment, without waiting for a cleanup.
            if (!$this->isItemConfigured($vehicle, $schedule->maintenance_item, $configMap)) {
                continue;
            }

            if (!array_key_exists($schedule->vehicle_id, $mileageMap)) {
                $mileageMap[$schedule->vehicle_id] = $this->currentMileage($schedule->vehicle_id);
            }

            $current = $mileageMap[$schedule->vehicle_id];

            if ($current === null) {
                continue;
            }

            $due = (int) $schedule->next_due_km;
            $alertBefore = (int) ($schedule->alert_before_km ?: VehicleMaintenanceConfiguration::UPCOMING_ALERT_KM);
            $stage = $this->alertStage($current, $due, $alertBefore);

            if ($stage === null) {
                continue;
            }

            if ($stage === 'due') {
                $title = 'Maintenance Due';
                $remaining = 0;
                $message = "Vehicle {$vehicle->vehicle_no} has reached its {$schedule->maintenance_item} maintenance interval "
                    . "(due at " . number_format($due) . " KM, current " . number_format($current) . " KM). "
                    . "Please perform maintenance immediately.";
            } else {
                $title = 'Upcoming Maintenance';
                $remaining = $due - $current;
                $message = "Vehicle {$vehicle->vehicle_no} is approaching its {$schedule->maintenance_item} service. "
                    . "Maintenance is due in " . number_format($remaining) . " KM (at " . number_format($due) . " KM).";
            }

            $alerts->push([
                'id'           => $schedule->vehicle_id . '-' . $schedule->id,
                'vehicle_id'   => (int) $schedule->vehicle_id,
                'vehicle_no'   => $vehicle->vehicle_no,
                'item'         => $schedule->maintenance_item,
                'stage'        => $stage,
                'title'        => $title,
                'message'      => $message,
                'current_km'   => $current,
                'due_km'       => $due,
                'remaining_km' => $remaining,
            ]);
        }

        if (!empty($filters['vehicle_id'])) {
            $alerts = $alerts->where('vehicle_id', (int) $filters['vehicle_id']);
        }

        if (!empty($filters['title'])) {
            $alerts = $alerts->where('title', $filters['title']);
        }

        // Due alerts first, then Upcoming; within each group, most urgent first.
        return $alerts
            ->sortBy(fn ($alert) => ($alert['stage'] === 'due' ? 0 : 10_000_000) + $alert['remaining_km'])
            ->values();
    }

    /**
     * Which alert a reading puts an item in: 'due', 'upcoming', or null when
     * it is not close yet.
     *
     * The dashboard and the resync dry run both ask here, so the number of
     * alerts the dry run promises is the number the dashboard then shows.
     */
    public function alertStage(?int $current, int $due, int $alertBefore): ?string
    {
        if ($current === null) {
            return null;
        }

        if ($current >= $due) {
            return 'due';
        }

        return $current >= $due - $alertBefore ? 'upcoming' : null;
    }

    /**
     * Does the vehicle's make + model still carry a reading for this item?
     *
     * Configurations are looked up once per make + model and remembered for
     * the rest of the call, so checking every schedule row costs nothing.
     *
     * @param  array<string, ?VehicleMaintenanceConfiguration>  $configMap
     */
    private function isItemConfigured(Vehicle $vehicle, string $item, array &$configMap): bool
    {
        $key = $vehicle->make . '|' . $vehicle->model;

        if (!array_key_exists($key, $configMap)) {
            $configMap[$key] = VehicleMaintenanceConfiguration::forVehicle($vehicle->make, $vehicle->model);
        }

        $interval = $configMap[$key]?->intervalFor($item);

        return $interval !== null && $interval > 0;
    }

    /**
     * Titles used to populate the dashboard "Alert" filter dropdown.
     *
     * @return array<int, string>
     */
    public function alertFilterTitles(): array
    {
        return ['Upcoming Maintenance', 'Maintenance Due'];
    }

    /**
     * Where counting starts for an item on a vehicle (reading + service date).
     *
     * The latest predictive service, if there has been one. Otherwise the
     * vehicle's opening reading with no date, so an item nobody has serviced
     * yet still falls due once the vehicle has run a full interval since it
     * joined. That first alert is the reason to monitor the item at all.
     *
     * It used to start from whatever the vehicle read on the day the row was
     * created - the day the configuration was saved, or the alert list was
     * next opened. JZ-8960 joined at 41,235 KM and has never had its Fuel
     * Filter (Large) changed, but its row was created at 57,431, so the
     * 20,000 KM item was not due until 77,431 and the first alert never came.
     * Counted from the opening reading it is due at 61,235.
     *
     * @return array{0: int|null, 1: \Illuminate\Support\Carbon|string|null}
     */
    public function baselineFor(int $vehicleId, string $item): array
    {
        $lastMaint = $this->latestPredictiveMaintenanceFor($vehicleId, $item);

        if ($lastMaint) {
            return [(int) $lastMaint->odometer_reading, $lastMaint->service_date];
        }

        return [$this->openingMileage($vehicleId), null];
    }

    /**
     * The latest completed predictive maintenance for a vehicle + item.
     */
    private function latestPredictiveMaintenanceFor(int $vehicleId, string $item): ?VehicleMaintenance
    {
        return VehicleMaintenance::where('vehicle_id', $vehicleId)
            ->where('is_active', 1)
            ->where('maintenance_type', 'predictive')
            ->whereHas('workDones', fn ($q) => $q->where('name', $item))
            ->orderByDesc('service_date')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Ensure baselines exist for every vehicle whose make + model is configured.
     */
    private function syncMonitoredVehicles(): void
    {
        VehicleMaintenanceConfiguration::where('is_active', 1)
            ->get()
            ->each(fn (VehicleMaintenanceConfiguration $config) => $this->syncConfiguration($config));
    }
}
