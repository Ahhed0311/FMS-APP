<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a Station Master to the stations assigned to them.
 *
 * While a Station Master is signed in (portal or mobile app), every query on
 * stations, vehicles, drivers and attendance records is limited to their
 * stations by global scopes on those models. That covers lists, marking
 * sheets, monthly pages, exports and opening a record by its address, which
 * then gives "not found". Saving also checks every vehicle and driver it is
 * given (see assertDrivers / assertVehicles), replacements included.
 *
 * Everyone else (stationIds() === null) is not affected at all.
 *
 * A driver's station is the station of their vehicle; a driver with no
 * vehicle (a pool driver) uses their own station - the same rule as
 * Driver::station_name.
 */
class StationAccess
{
    private static int $bypassDepth = 0;

    /**
     * Station ids the signed-in user is limited to, or null when they are
     * not limited. An empty array means a Station Master with no station
     * assigned yet: they see nothing.
     */
    public static function stationIds(): ?array
    {
        if (self::$bypassDepth > 0 || ! Auth::hasUser()) {
            return null;
        }

        $user = Auth::user();

        if (! $user instanceof User || ! $user->isStationMaster()) {
            return null;
        }

        return $user->assignedStationIds();
    }

    /** Runs $callback with no station limits (for shared bookkeeping services). */
    public static function bypass(callable $callback): mixed
    {
        self::$bypassDepth++;

        try {
            return $callback();
        } finally {
            self::$bypassDepth--;
        }
    }

    // ------------------------------------------------------------ scopes

    public static function scopeStations(Builder $query): void
    {
        $ids = self::stationIds();
        if ($ids !== null) {
            $query->whereIn($query->qualifyColumn('id'), self::orNone($ids));
        }
    }

    public static function scopeVehicles(Builder $query): void
    {
        $ids = self::stationIds();
        if ($ids !== null) {
            $query->whereIn($query->qualifyColumn('station_id'), self::orNone($ids));
        }
    }

    public static function scopeDrivers(Builder $query): void
    {
        $ids = self::stationIds();
        if ($ids !== null) {
            self::whereDriverInStations($query->getQuery(), $query->getModel()->getTable(), $ids);
        }
    }

    public static function scopeDriverAttendances(Builder $query): void
    {
        $ids = self::stationIds();
        if ($ids !== null) {
            $query->whereIn($query->qualifyColumn('driver_id'), self::driverIdsSubquery($ids));
        }
    }

    public static function scopeVehicleAttendances(Builder $query): void
    {
        $ids = self::stationIds();
        if ($ids !== null) {
            $query->whereIn($query->qualifyColumn('vehicle_id'), self::vehicleIdsSubquery($ids));
        }
    }

    // ------------------------------------------------------------ checks when saving

    /**
     * Fails validation unless every driver id is in the user's stations.
     *
     * @param  array<string, mixed>  $idsByField  field name => driver id
     */
    public static function assertDrivers(array $idsByField): void
    {
        $ids = self::stationIds();
        if ($ids === null) {
            return;
        }

        $wanted = collect($idsByField)->filter()->map(fn ($id) => (int) $id);
        $allowed = DB::query()->fromSub(self::driverIdsSubquery($ids), 'allowed')
            ->whereIn('id', $wanted->unique()->values())
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        self::fail($wanted, $allowed, 'This driver is not in your station.');
    }

    /**
     * Fails validation unless every vehicle id is in the user's stations.
     *
     * @param  array<string, mixed>  $idsByField  field name => vehicle id
     */
    public static function assertVehicles(array $idsByField): void
    {
        $ids = self::stationIds();
        if ($ids === null) {
            return;
        }

        $wanted = collect($idsByField)->filter()->map(fn ($id) => (int) $id);
        $allowed = DB::query()->fromSub(self::vehicleIdsSubquery($ids), 'allowed')
            ->whereIn('id', $wanted->unique()->values())
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        self::fail($wanted, $allowed, 'This vehicle is not in your station.');
    }

    // ------------------------------------------------------------ internals

    private static function fail($wanted, array $allowed, string $message): void
    {
        $errors = $wanted
            ->reject(fn ($id) => in_array($id, $allowed, true))
            ->map(fn () => [$message])
            ->all();

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<int> */
    private static function orNone(array $ids): array
    {
        return $ids === [] ? [0] : $ids;
    }

    private static function vehicleIdsSubquery(array $ids)
    {
        return DB::table('vehicles')->select('vehicles.id')->whereIn('vehicles.station_id', self::orNone($ids));
    }

    private static function driverIdsSubquery(array $ids)
    {
        $query = DB::table('drivers')->select('drivers.id');
        self::whereDriverInStations($query, 'drivers', $ids);

        return $query;
    }

    /** A driver is in the stations through their vehicle, or (no vehicle station) their own station. */
    private static function whereDriverInStations($query, string $table, array $ids): void
    {
        $ids = self::orNone($ids);

        $query->where(function ($w) use ($table, $ids) {
            $w->whereIn("{$table}.vehicle_id", self::vehicleIdsSubquery($ids))
                ->orWhere(function ($own) use ($table, $ids) {
                    $own->whereIn("{$table}.station_id", $ids)
                        ->whereNotExists(function ($v) use ($table) {
                            $v->from('vehicles as station_access_vehicle')
                                ->whereColumn('station_access_vehicle.id', "{$table}.vehicle_id")
                                ->whereNotNull('station_access_vehicle.station_id');
                        });
                });
        });
    }
}
