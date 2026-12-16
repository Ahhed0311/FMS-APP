<?php

namespace App\Services;

use App\Models\DriversAttendance;
use App\Models\Vehicle;
use App\Models\VehicleDriverReplacementLog;
use App\Models\VehiclePoolDriver;
use Carbon\Carbon;

/**
 * Works out, for one date, which driver actually drove each vehicle and
 * records replacements in vehicle_driver_replacement_logs.
 *
 * Lifted out of DriversAttendanceController, unchanged, so the mobile app's API
 * marks attendance exactly the way the portal screen does, rather than a
 * near-enough copy of it that drifts apart later (the same reason
 * DriverAvailabilitySync exists).
 */
class DriverReplacementSync
{
    /** Statuses that mean the driver did not drive that day. */
    private const UNAVAILABLE = [
        'absent',
        'leave',
        'off day',
        'inspection',
        'under maintenance',
        'under maintanance',
    ];

    public function forDate(string $date, array $driverIds): void
    {
        // Shared bookkeeping across stations: never limited by a Station Master's stations.
        \App\Support\StationAccess::bypass(fn () => $this->syncDate($date, $driverIds));
    }

    private function syncDate(string $date, array $driverIds): void
    {
        $driverIds = collect($driverIds)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($driverIds->isEmpty()) {
            return;
        }

        $vehicleIds = Vehicle::query()
            ->whereIn('primary_driver_id', $driverIds)
            ->pluck('id')
            ->merge(
                VehiclePoolDriver::query()
                    ->whereIn('driver_id', $driverIds)
                    ->pluck('vehicle_id')
            )
            ->unique()
            ->values();

        if ($vehicleIds->isEmpty()) {
            return;
        }

        $vehicles = Vehicle::with(['primaryDriver', 'poolDrivers'])
            ->whereIn('id', $vehicleIds)
            ->get();

        foreach ($vehicles as $vehicle) {
            $this->forVehicle($vehicle, $date);
        }
    }

    public function forVehicle(Vehicle $vehicle, string $date): void
    {
        // Shared bookkeeping across stations: never limited by a Station Master's stations.
        \App\Support\StationAccess::bypass(fn () => $this->syncVehicle($vehicle, $date));
    }

    private function syncVehicle(Vehicle $vehicle, string $date): void
    {
        if (! $vehicle->primaryDriver) {
            return;
        }

        $date = Carbon::parse($date)->toDateString();

        $relevantDriverIds = collect([$vehicle->primary_driver_id])
            ->merge($vehicle->poolDrivers->pluck('id'))
            ->filter()
            ->unique()
            ->values();

        $attendances = DriversAttendance::with('attendanceStatus')
            ->whereDate('date', $date)
            ->where('is_active', 1)
            ->whereIn('driver_id', $relevantDriverIds)
            ->get()
            ->keyBy('driver_id');

        foreach ($attendances as $attendance) {
            $attendance->forceFill([
                'vehicle_id' => null,
                'original_driver_id' => null,
                'replacement_driver_id' => null,
                'is_replacement' => false,
            ])->save();
        }

        $primaryAttendance = $attendances->get($vehicle->primary_driver_id);

        if ($primaryAttendance && ! $this->attendanceMeansUnavailable($primaryAttendance)) {
            $primaryAttendance->forceFill([
                'vehicle_id' => $vehicle->id,
                'original_driver_id' => $vehicle->primary_driver_id,
                'replacement_driver_id' => null,
                'is_replacement' => false,
            ])->save();

            VehicleDriverReplacementLog::where('vehicle_id', $vehicle->id)
                ->whereDate('date', $date)
                ->delete();

            return;
        }

        $explicitReplacementAttendance = $attendances
            ->first(function (DriversAttendance $attendance) use ($vehicle) {
                return $attendance->is_replacement
                    && (int) $attendance->original_driver_id === (int) $vehicle->primary_driver_id
                    && ! $this->attendanceMeansUnavailable($attendance);
            });

        $replacementAttendance = $explicitReplacementAttendance ?: $vehicle->poolDrivers
            ->sortBy('id')
            ->map(fn ($poolDriver) => $attendances->get($poolDriver->id))
            ->first(fn ($attendance) => $attendance && ! $this->attendanceMeansUnavailable($attendance));

        if (! $replacementAttendance) {
            VehicleDriverReplacementLog::where('vehicle_id', $vehicle->id)
                ->whereDate('date', $date)
                ->delete();

            return;
        }

        $replacementAttendance->forceFill([
            'vehicle_id' => $vehicle->id,
            'original_driver_id' => $vehicle->primary_driver_id,
            'replacement_driver_id' => $replacementAttendance->driver_id,
            'is_replacement' => true,
        ])->save();

        VehicleDriverReplacementLog::updateOrCreate(
            [
                'vehicle_id' => $vehicle->id,
                'date' => $date,
            ],
            [
                'main_driver_id' => $vehicle->primary_driver_id,
                'replacement_driver_id' => $replacementAttendance->driver_id,
                'drivers_attendance_id' => $replacementAttendance->id,
                'notes' => 'Attendance captured against replacement pool driver.',
            ]
        );
    }

    public function attendanceMeansUnavailable(DriversAttendance $attendance): bool
    {
        $statusName = strtolower(trim((string) optional($attendance->attendanceStatus)->name));

        return in_array($statusName, self::UNAVAILABLE, true);
    }
}
