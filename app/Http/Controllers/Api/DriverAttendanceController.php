<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceStatus;
use App\Models\Driver;
use App\Models\DriversAttendance;
use App\Models\DriverStatus;
use App\Models\Station;
use App\Services\DriverAvailabilitySync;
use App\Services\DriverReplacementSync;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Driver Attendance for the FMS mobile app.
 *
 * Each action mirrors the portal screen of the same name in
 * Admin\DriversAttendanceController: the same queries, the same checks and the
 * same messages. Saving goes through the same DriverAvailabilitySync and
 * DriverReplacementSync services the portal uses, so attendance marked from a
 * phone is indistinguishable from attendance marked on the portal.
 */
class DriverAttendanceController extends Controller
{
    /** The statuses the portal's "Add Driver Attendance" and edit screens offer. */
    private const SCREEN_STATUSES = ['Present', 'Absent', 'OFF'];

    public function __construct(
        private DriverAvailabilitySync $availability,
        private DriverReplacementSync $replacements,
    ) {
    }

    /** Mirrors index(): attendance between two dates, newest first. */
    public function index(Request $request)
    {
        $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $fromDate = $request->filled('from_date') ? Carbon::parse($request->from_date) : Carbon::now()->startOfMonth();
        $toDate = $request->filled('to_date') ? Carbon::parse($request->to_date) : Carbon::now();

        $base = DriversAttendance::query()
            ->where('drivers_attendances.is_active', 1)
            ->whereBetween('drivers_attendances.date', [$fromDate->toDateString(), $toDate->toDateString()]);

        if ($request->filled('search')) {
            $search = '%' . trim($request->search) . '%';
            $base->whereHas('driver', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('full_name', 'like', $search)
                        ->orWhere('cnic_no', 'like', $search);
                });
            });
        }

        $statusCounts = (clone $base)
            ->join('attendance_status', 'attendance_status.id', '=', 'drivers_attendances.status')
            ->selectRaw('attendance_status.name as name, COUNT(*) as total')
            ->groupBy('attendance_status.name')
            ->pluck('total', 'name')
            ->mapWithKeys(fn ($total, $name) => [strtolower((string) $name) => (int) $total]);

        $page = $base
            ->with([
                'driver.shiftTiming',
                'driver.driverStatus',
                'driver.vehicle.station',
                'driver.station',
                'attendanceStatus',
                'vehicle.station',
                'originalDriver',
                'replacementDriver',
            ])
            ->orderBy('drivers_attendances.id', 'DESC')
            ->paginate((int) $request->input('per_page', 50));

        return response()->json([
            'filters' => [
                'from_date' => $fromDate->toDateString(),
                'to_date' => $toDate->toDateString(),
            ],
            'summary' => [
                'present_count' => $statusCounts->get('present', 0),
                'absent_count' => $statusCounts->get('absent', 0),
                'total' => $page->total(),
            ],
            'data' => collect($page->items())->map(fn (DriversAttendance $attendance) => $this->attendanceRow($attendance))->values(),
            'meta' => $this->pageMeta($page),
        ]);
    }

    /** Mirrors create(): everything the "Add Driver Attendance" sheet shows. */
    public function formData(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $request->input('date', now()->toDateString());

        $stations = Station::where('is_active', 1)->orderBy('area')->get(['id', 'area']);

        $driverStatuses = DriverStatus::where('is_active', 1)->orderBy('name')->get(['id', 'name']);

        $drivers = Driver::with([
            'driverStatus',
            'shiftTiming',
            'station',
            'vehicle.station',
            'vehicle.poolDrivers' => function ($query) {
                $query->where('drivers.is_active', 1)
                    ->where('drivers.is_available', 1)
                    ->where('drivers.driver_type', 'pool')
                    ->orderBy('drivers.full_name');
            },
        ])
            ->where('drivers.is_active', 1)
            // Same rule as the portal: every employed driver stays markable,
            // whatever `is_available` says, unless their status is "Left".
            ->where(function ($query) {
                $query->whereNull('drivers.driver_status_id')
                    ->orWhereHas('driverStatus', function ($status) {
                        $status->whereRaw('LOWER(TRIM(name)) <> ?', ['left']);
                    });
            })
            ->whereIn('drivers.driver_type', ['regular', 'pool'])
            ->orderByRaw("CASE WHEN drivers.driver_type = 'regular' THEN 0 ELSE 1 END")
            ->orderBy('drivers.full_name', 'ASC')
            ->select('drivers.*')
            ->get();

        $marked = DriversAttendance::with('attendanceStatus')
            ->where('is_active', 1)
            ->where('date', $date)
            ->get()
            ->keyBy('driver_id');

        return response()->json([
            'date' => $date,
            'server_date' => now()->toDateString(),
            'statuses' => $this->screenStatuses(),
            'replace_status_id' => $this->replaceStatusId(),
            'driver_statuses' => $driverStatuses,
            'stations' => $stations,
            'drivers' => $drivers->map(function (Driver $driver) use ($marked) {
                $attendance = $marked->get($driver->id);

                return [
                    'id' => $driver->id,
                    'full_name' => $driver->full_name,
                    'label' => $driver->full_name . ($driver->driver_type === 'pool' ? ' (Pool)' : ' (Regular)'),
                    'driver_type' => $driver->driver_type,
                    'cnic_no' => $driver->cnic_no,
                    'father_name' => $driver->father_name,
                    'station_id' => $driver->vehicle?->station_id ?? $driver->station_id,
                    'station_name' => $driver->station_name,
                    'shift' => $this->shiftLabel($driver->shiftTiming),
                    'driver_status_id' => $driver->driver_status_id,
                    'driver_status' => $driver->driverStatus->name ?? 'N/A',
                    'vehicle_no' => $driver->vehicle?->vehicle_no,
                    'pool_drivers' => (optional($driver->vehicle)->poolDrivers ?? collect())
                        ->map(fn (Driver $pool) => ['id' => $pool->id, 'full_name' => $pool->full_name])
                        ->values(),
                    'marked' => $attendance ? [
                        'attendance_id' => $attendance->id,
                        'status_id' => (int) $attendance->status,
                        'status_name' => $attendance->attendanceStatus?->name,
                    ] : null,
                ];
            })->values(),
        ]);
    }

    /** Mirrors store(), with rows sent as JSON instead of form fields. */
    public function store(Request $request)
    {
        $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.driver_id' => ['required', 'integer'],
            'rows.*.status_id' => ['required', 'integer'],
            'rows.*.replacement_driver_id' => ['nullable', 'integer'],
        ], [
            'rows.required' => 'Please select attendance for at least one driver.',
            'rows.min' => 'Please select attendance for at least one driver.',
        ]);

        $date = $request->input('date');
        $rows = array_values($request->input('rows', []));
        $replaceStatusId = $this->replaceStatusId();
        $allowedStatusIds = $this->allowedStatusIds();

        // A Station Master may only mark drivers (and replacements) of their own stations.
        $stationChecked = [];
        foreach ($rows as $i => $row) {
            $stationChecked["rows.$i.driver_id"] = $row['driver_id'] ?? null;
            $stationChecked["rows.$i.replacement_driver_id"] = $row['replacement_driver_id'] ?? null;
        }
        \App\Support\StationAccess::assertDrivers($stationChecked);

        $fieldErrors = [];
        $toInsert = [];
        $seenDriverIds = [];

        foreach ($rows as $i => $row) {
            $driverId = (int) ($row['driver_id'] ?? 0);
            $statusId = (int) ($row['status_id'] ?? 0);

            if (! in_array($statusId, $allowedStatusIds, true)) {
                $fieldErrors["rows.$i.status_id"] = 'Invalid attendance status selected.';
                continue;
            }

            $driver = $driverId > 0 ? Driver::with(['vehicle.poolDrivers'])->find($driverId) : null;
            if (! $driver) {
                $fieldErrors["rows.$i.driver_id"] = 'This driver no longer exists.';
                continue;
            }

            $isReplacement = $replaceStatusId !== null && $statusId === $replaceStatusId;
            $replacementDriverId = (int) ($row['replacement_driver_id'] ?? 0);
            $attendanceDriverId = $driverId;

            if ($isReplacement) {
                if ($replacementDriverId <= 0) {
                    $fieldErrors["rows.$i.replacement_driver_id"] = 'Replacement pool driver is required when attendance is Replace.';
                    continue;
                }

                if (! $driver->vehicle) {
                    $fieldErrors["rows.$i.replacement_driver_id"] = 'This driver does not have a vehicle assigned for replacement.';
                    continue;
                }

                $poolDriverIds = $driver->vehicle->poolDrivers->pluck('id')->map(fn ($id) => (int) $id)->all();
                if (! in_array($replacementDriverId, $poolDriverIds, true)) {
                    $fieldErrors["rows.$i.replacement_driver_id"] = 'Selected replacement driver is not assigned in the vehicle pool.';
                    continue;
                }

                $replacementDriver = $driver->vehicle->poolDrivers->firstWhere('id', $replacementDriverId);
                if (! $replacementDriver || $replacementDriver->driver_type !== 'pool' || ! $replacementDriver->is_active || ! $replacementDriver->is_available) {
                    $fieldErrors["rows.$i.replacement_driver_id"] = 'Selected replacement driver is not available.';
                    continue;
                }

                $attendanceDriverId = $replacementDriverId;
            }

            $errorField = $isReplacement ? "rows.$i.replacement_driver_id" : "rows.$i.status_id";

            // The portal's form cannot send one driver twice; a request can.
            if (isset($seenDriverIds[$attendanceDriverId])) {
                $fieldErrors[$errorField] = 'This driver is marked more than once in the same save.';
                continue;
            }
            $seenDriverIds[$attendanceDriverId] = true;

            $exists = DriversAttendance::where('date', $date)
                ->where('driver_id', $attendanceDriverId)
                ->where('is_active', 1)
                ->exists();

            if ($exists) {
                $fieldErrors[$errorField] = 'Attendance already marked for this driver on ' . Carbon::parse($date)->format('d-M-Y') . '.';
                continue;
            }

            $toInsert[] = [
                'driver_id' => $attendanceDriverId,
                'vehicle_id' => $driver->vehicle_id,
                'original_driver_id' => $isReplacement ? $driverId : null,
                'replacement_driver_id' => $isReplacement ? $replacementDriverId : null,
                'is_replacement' => $isReplacement,
                'date' => $date,
                'status' => $statusId,
            ];
        }

        if (! empty($fieldErrors)) {
            throw ValidationException::withMessages($fieldErrors);
        }

        $ids = DB::transaction(function () use ($toInsert, $date) {
            $changedDriverIds = [];
            $ids = [];

            foreach ($toInsert as $row) {
                $attendance = DriversAttendance::create($row);
                $ids[] = $attendance->id;
                $changedDriverIds[] = (int) $attendance->driver_id;
                if ($attendance->original_driver_id) {
                    $changedDriverIds[] = (int) $attendance->original_driver_id;
                }
                if ($attendance->replacement_driver_id) {
                    $changedDriverIds[] = (int) $attendance->replacement_driver_id;
                }
                $this->availability->forDriver($attendance->driver_id, (int) $attendance->status);
            }

            $this->replacements->forDate($date, $changedDriverIds);

            return $ids;
        });

        return response()->json([
            'message' => 'Driver Attendance marked successfully',
            'saved' => count($ids),
            'attendance_ids' => $ids,
        ], 201);
    }

    /** Mirrors show() and the options of edit(). */
    public function show(int $id)
    {
        $attendance = $this->findActive($id);
        $attendance->load([
            'driver.shiftTiming',
            'driver.driverStatus',
            'driver.vehicle.station',
            'driver.station',
            'attendanceStatus',
            'vehicle.station',
            'originalDriver',
            'replacementDriver',
            'vehicle.poolDrivers' => function ($query) {
                $query->where('drivers.is_active', 1)
                    ->where('drivers.is_available', 1)
                    ->orderBy('drivers.full_name');
            },
        ]);

        $attendanceDate = $attendance->date ? Carbon::parse($attendance->date) : Carbon::now();
        $statusTable = (new AttendanceStatus())->getTable();

        $monthly = DriversAttendance::query()
            ->selectRaw("
                SUM(CASE WHEN LOWER({$statusTable}.name) = 'present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN LOWER({$statusTable}.name) = 'absent' THEN 1 ELSE 0 END) as absent_count
            ")
            ->join($statusTable, "{$statusTable}.id", '=', 'drivers_attendances.status')
            ->where('drivers_attendances.driver_id', $attendance->driver_id)
            ->where('drivers_attendances.is_active', 1)
            ->whereYear('drivers_attendances.date', $attendanceDate->year)
            ->whereMonth('drivers_attendances.date', $attendanceDate->month)
            ->first();

        return response()->json([
            'data' => $this->attendanceRow($attendance),
            'month' => [
                'label' => $attendanceDate->format('F Y'),
                'present_count' => (int) ($monthly->present_count ?? 0),
                'absent_count' => (int) ($monthly->absent_count ?? 0),
            ],
            'edit_options' => [
                'statuses' => $this->screenStatuses(),
                'replace_status_id' => $this->replaceStatusId(),
                'pool_drivers' => (optional($attendance->vehicle)->poolDrivers ?? collect())
                    ->map(fn (Driver $pool) => ['id' => $pool->id, 'full_name' => $pool->full_name])
                    ->values(),
                'replacement_driver_id' => $attendance->is_replacement ? $attendance->replacement_driver_id : null,
            ],
            'server_date' => now()->toDateString(),
        ]);
    }

    /** Mirrors update(). */
    public function update(Request $request, int $id)
    {
        $driverAttendance = $this->findActive($id);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'status_id' => ['required', 'integer'],
            'replacement_driver_id' => ['nullable', 'integer', 'exists:drivers,id'],
        ]);

        $date = $validated['date'];
        $status = (int) $validated['status_id'];

        if (! in_array($status, $this->allowedStatusIds(), true)) {
            throw ValidationException::withMessages(['status_id' => 'Invalid attendance status selected.']);
        }

        $replacementDriverId = (int) ($validated['replacement_driver_id'] ?? 0);
        $replaceStatusId = $this->replaceStatusId();

        if ($replaceStatusId !== null && $status === $replaceStatusId) {
            \App\Support\StationAccess::assertDrivers(['replacement_driver_id' => $replacementDriverId]);
        }
        $isReplacement = $replaceStatusId !== null && $status === $replaceStatusId;

        $mainDriver = $driverAttendance->originalDriver ?? $driverAttendance->driver;
        $vehicle = $driverAttendance->vehicle ?? $mainDriver?->vehicle;

        if (! $mainDriver) {
            throw ValidationException::withMessages(['date' => 'The driver for this attendance record no longer exists, so it cannot be updated.']);
        }

        if ($isReplacement) {
            if ($replacementDriverId <= 0) {
                throw ValidationException::withMessages(['replacement_driver_id' => 'Replacement pool driver is required when attendance is Replace.']);
            }

            if (! $vehicle) {
                throw ValidationException::withMessages(['replacement_driver_id' => 'Vehicle is required for a replacement attendance.']);
            }

            $vehicle->loadMissing(['poolDrivers' => function ($query) {
                $query->where('drivers.is_active', 1)
                    ->where('drivers.driver_type', 'pool')
                    ->where('drivers.is_available', 1);
            }]);

            $poolDriverIds = $vehicle->poolDrivers->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (! in_array($replacementDriverId, $poolDriverIds, true)) {
                throw ValidationException::withMessages(['replacement_driver_id' => 'Selected replacement driver is not assigned in the vehicle pool.']);
            }
        } else {
            $replacementDriverId = 0;
        }

        $attendanceDriverId = $isReplacement ? $replacementDriverId : (int) $mainDriver->id;

        $exists = DriversAttendance::where('driver_id', $attendanceDriverId)
            ->where('date', $date)
            ->where('is_active', 1)
            ->where('id', '!=', $driverAttendance->id)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['status_id' => 'Attendance already marked for this driver on ' . Carbon::parse($date)->format('d-M-Y') . '.']);
        }

        $originalDate = optional($driverAttendance->date)->toDateString() ?? (string) $driverAttendance->date;

        DB::transaction(function () use ($driverAttendance, $date, $status, $originalDate, $attendanceDriverId, $vehicle, $isReplacement, $mainDriver, $replacementDriverId) {
            $driverAttendance->update([
                'date' => $date,
                'status' => $status,
                'driver_id' => $attendanceDriverId,
                'vehicle_id' => $vehicle?->id,
                'original_driver_id' => $isReplacement ? $mainDriver->id : null,
                'replacement_driver_id' => $isReplacement ? $replacementDriverId : null,
                'is_replacement' => $isReplacement,
            ]);

            $changedDriverIds = collect([
                $mainDriver?->id,
                $driverAttendance->getOriginal('driver_id'),
                $attendanceDriverId,
                $replacementDriverId > 0 ? $replacementDriverId : null,
            ])->filter()->map(fn ($id) => (int) $id)->all();

            foreach (array_unique($changedDriverIds) as $changedDriverId) {
                $this->availability->forDriver($changedDriverId, (int) $status);
            }

            $this->replacements->forDate($date, $changedDriverIds);

            if ($originalDate && $originalDate !== $date) {
                $this->replacements->forDate($originalDate, $changedDriverIds);
            }
        });

        return response()->json(['message' => 'Driver Attendance updated successfully']);
    }

    /** Mirrors destroy(): the record is switched off, not removed. */
    public function destroy(int $id)
    {
        $driverAttendance = $this->findActive($id);

        $date = optional($driverAttendance->date)->toDateString() ?? (string) $driverAttendance->date;
        $driverId = (int) $driverAttendance->driver_id;

        $driverAttendance->is_active = 0;
        $driverAttendance->save();
        $this->replacements->forDate($date, [$driverId]);

        return response()->json(['message' => 'Driver Attendance deleted successfully.']);
    }

    /** Mirrors monthlyIndex(). */
    public function monthlyIndex(Request $request)
    {
        $monthDate = $this->resolveMonthDate($request->input('month'));
        $monthStart = $monthDate->copy()->startOfMonth()->toDateString();
        $monthEnd = $monthDate->copy()->endOfMonth()->toDateString();

        $statuses = AttendanceStatus::where('is_active', 1)->get()
            ->keyBy(fn (AttendanceStatus $status) => strtolower((string) $status->name));
        $presentStatusId = $statuses->has('present') ? (int) $statuses->get('present')->id : null;
        $absentStatusId = $statuses->has('absent') ? (int) $statuses->get('absent')->id : null;

        $inMonth = function ($query) use ($monthStart, $monthEnd) {
            $query->where('is_active', 1)->whereBetween('date', [$monthStart, $monthEnd]);
        };
        $withStatus = function (?int $statusId) use ($inMonth) {
            return function ($query) use ($inMonth, $statusId) {
                $inMonth($query);

                if ($statusId) {
                    $query->where('status', $statusId);
                } else {
                    $query->whereRaw('1 = 0');
                }
            };
        };

        $drivers = Driver::with(['vehicle.station', 'station'])
            ->whereHas('attendances', $inMonth)
            ->withCount([
                'attendances as total_working_days' => $inMonth,
                'attendances as total_present' => $withStatus($presentStatusId),
                'attendances as total_absent' => $withStatus($absentStatusId),
            ])
            ->orderBy('full_name')
            ->get();

        return response()->json([
            'month' => $monthDate->format('Y-m'),
            'month_label' => $monthDate->format('F Y'),
            'drivers' => $drivers->map(fn (Driver $driver) => [
                'id' => $driver->id,
                'full_name' => $driver->full_name,
                'cnic_no' => $driver->cnic_no ?: 'N/A',
                'station_name' => $driver->station_name,
                'vehicle_no' => $driver->vehicle?->vehicle_no ?? 'N/A',
                'total_working_days' => (int) $driver->total_working_days,
                'total_present' => (int) $driver->total_present,
                'total_absent' => (int) $driver->total_absent,
            ])->values(),
        ]);
    }

    /** Mirrors monthlyShow(): one driver's month, day by day. */
    public function monthlyShow(Request $request, int $driverId)
    {
        $driver = Driver::with(['vehicle.station', 'station', 'shiftTiming'])->find($driverId)
            ?? abort(404, 'Driver not found.');

        $monthDate = $this->resolveMonthDate($request->input('month'));
        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();

        $records = DriversAttendance::with(['attendanceStatus', 'vehicle', 'originalDriver', 'replacementDriver'])
            ->where('driver_id', $driver->id)
            ->where('is_active', 1)
            ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->orderBy('date')
            ->get()
            ->keyBy(fn (DriversAttendance $attendance) => Carbon::parse($attendance->date)->toDateString());

        $rows = $this->buildMonthlyCalendarRows($driver, $monthStart, $monthEnd, $records);

        return response()->json([
            'driver' => [
                'id' => $driver->id,
                'full_name' => $driver->full_name,
                'cnic_no' => $driver->cnic_no ?: 'N/A',
                'station_name' => $driver->station_name,
                'vehicle_no' => $driver->vehicle?->vehicle_no ?? 'N/A',
            ],
            'month' => $monthDate->format('Y-m'),
            'month_label' => $monthDate->format('F Y'),
            'summary' => [
                'total_working_days' => $rows->whereNotIn('status_key', ['no_record'])->count(),
                'present_count' => $rows->where('status_key', 'present')->count(),
                'absent_count' => $rows->where('status_key', 'absent')->count(),
            ],
            'status_filters' => [
                ['key' => 'present', 'label' => 'Present'],
                ['key' => 'absent', 'label' => 'Absent'],
                ['key' => 'leave', 'label' => 'Leave'],
                ['key' => 'off', 'label' => 'Off'],
                ['key' => 'off day', 'label' => 'Off Day'],
                ['key' => 'replace', 'label' => 'Replace'],
                ['key' => 'no_record', 'label' => 'No Record'],
            ],
            'rows' => $rows->values(),
        ]);
    }

    // ------------------------------------------------------------------

    private function findActive(int $id): DriversAttendance
    {
        return DriversAttendance::where('is_active', 1)->find($id)
            ?? abort(404, 'This attendance record was not found. It may have been deleted.');
    }

    private function attendanceRow(DriversAttendance $attendance): array
    {
        $driver = $attendance->driver;

        return [
            'id' => $attendance->id,
            'date' => optional($attendance->date)->toDateString(),
            'status' => [
                'id' => (int) $attendance->status,
                'name' => $attendance->attendanceStatus?->name ?? 'N/A',
            ],
            'driver_id' => $driver?->id,
            'driver_name' => $driver?->full_name ?? 'Driver Deleted',
            'driver_type' => $driver?->driver_type,
            'cnic_no' => $driver?->cnic_no ?: 'N/A',
            'station' => $driver?->station_name ?? ($attendance->vehicle?->station?->area ?: 'N/A'),
            'vehicle_no' => $attendance->vehicle?->vehicle_no ?? 'N/A',
            'original_driver' => $attendance->originalDriver?->full_name ?? $driver?->full_name ?? 'N/A',
            'replacement' => $attendance->is_replacement
                ? ($attendance->replacementDriver?->full_name ?? $driver?->full_name ?? 'N/A')
                : 'No',
            'is_replacement' => (bool) $attendance->is_replacement,
            'driver_status' => $driver?->driverStatus?->name ?? 'N/A',
            'shift' => $this->shiftLabel($driver?->shiftTiming),
        ];
    }

    /** Same text as the portal: "Morning (09:00 AM - 09:00 PM)". */
    private function shiftLabel($shift): string
    {
        if (! $shift) {
            return 'N/A';
        }

        $times = ($shift->start_time && $shift->end_time)
            ? ' (' . Carbon::parse($shift->start_time)->format('h:i A') . ' - ' . Carbon::parse($shift->end_time)->format('h:i A') . ')'
            : '';

        return ($shift->name ?? 'N/A') . $times;
    }

    private function screenStatuses()
    {
        return AttendanceStatus::where('is_active', 1)
            ->whereIn('name', self::SCREEN_STATUSES)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->reject(fn ($status) => in_array(strtolower(trim($status->name)), ['replace', 'leave', 'leave remove'], true))
            ->values();
    }

    /** The screen statuses, plus Replace, which store() and update() also accept. */
    private function allowedStatusIds(): array
    {
        return $this->screenStatuses()->pluck('id')->map(fn ($id) => (int) $id)
            ->push($this->replaceStatusId())
            ->filter()
            ->values()
            ->all();
    }

    private function replaceStatusId(): ?int
    {
        $statusId = AttendanceStatus::query()
            ->where('is_active', 1)
            ->whereRaw('LOWER(name) = ?', ['replace'])
            ->value('id');

        return $statusId ? (int) $statusId : null;
    }

    private function resolveMonthDate(?string $month): Carbon
    {
        try {
            return Carbon::createFromFormat('Y-m', (string) ($month ?: now()->format('Y-m')))->startOfMonth();
        } catch (\Throwable) {
            return now()->startOfMonth();
        }
    }

    /**
     * Same rows as DriversAttendanceController::buildMonthlyCalendarRows():
     * one per day, unmarked Sundays shown as Off.
     */
    private function buildMonthlyCalendarRows(Driver $driver, Carbon $monthStart, Carbon $monthEnd, $records)
    {
        $rows = collect();
        $cursor = $monthStart->copy();

        while ($cursor->lte($monthEnd)) {
            $dateKey = $cursor->toDateString();
            $attendance = $records->get($dateKey);
            $statusName = strtolower(trim((string) optional(optional($attendance)->attendanceStatus)->name));
            $statusKey = $statusName !== '' ? $statusName : 'no_record';
            $statusLabel = $attendance?->attendanceStatus?->name ?? 'No Record';

            if ($statusKey === 'no_record' && $cursor->isSunday()) {
                $statusLabel = 'Off';
                $statusKey = 'off';
            }

            $rows->push([
                'date' => $dateKey,
                'day_name' => $cursor->format('l'),
                'vehicle' => $attendance?->vehicle?->vehicle_no ?? $driver->vehicle?->vehicle_no ?? 'N/A',
                'status_label' => $statusLabel,
                'status_key' => $statusKey,
                'is_replacement' => (bool) ($attendance?->is_replacement ?? false),
                'original_driver' => $attendance?->originalDriver?->full_name,
                'replacement_driver' => $attendance?->replacementDriver?->full_name,
            ]);

            $cursor->addDay();
        }

        return $rows;
    }

    private function pageMeta($page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }
}
