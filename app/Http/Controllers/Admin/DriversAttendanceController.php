<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DriversAttendance;
use App\Models\Driver;
use App\Models\DriverStatus;
use App\Models\AttendanceStatus;
use App\Models\Station;
use App\Models\Vehicle;
use App\Models\VehicleDriverReplacementLog;
use App\Models\VehiclePoolDriver;
use App\Services\VehicleDriverAssignmentService;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DriversAttendanceController extends Controller
{
    public function __construct(private VehicleDriverAssignmentService $vehicleDriverAssignmentService)
    {
        if (!auth()->user()->hasPermission('driver_attendances')) {
            abort(403, 'You do not have permission to access this page.');
        }
    }
    public function index(Request $request)
    {
        $fromDate = $request->filled('from_date') ? Carbon::parse($request->from_date) : Carbon::now()->startOfMonth();
        $toDate = $request->filled('to_date') ? Carbon::parse($request->to_date) : Carbon::now();

        $driverAttendances = DriversAttendance::with([
            'driver.shiftTiming',
            'driver.driverStatus',
            // Station is resolved from the driver's vehicle first, falling back to
            // the driver's own station (pool drivers carry their station directly).
            'driver.vehicle.station',
            'driver.station',
            'attendanceStatus',
            'vehicle.station',
            'originalDriver',
            'replacementDriver',
        ])
            ->where('is_active', 1)
            ->whereBetween('date', [
                $fromDate->toDateString(),
                $toDate->toDateString(),
            ])
            ->orderBy('id', 'DESC')
            ->get();
        $presentCount = $driverAttendances->filter(function ($attendance) {
            return strtolower((string) optional($attendance->attendanceStatus)->name) === 'present';
        })->count();

        $absentCount = $driverAttendances->filter(function ($attendance) {
            return strtolower((string) optional($attendance->attendanceStatus)->name) === 'absent';
        })->count();

        return view('admin.driverAttendances.index', compact('driverAttendances', 'presentCount', 'absentCount'));
    }

    public function monthlyIndex(Request $request)
    {
        $monthDate = $this->resolveMonthDate($request->input('month', now()->format('Y-m')));
        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();

        $attendanceStatuses = AttendanceStatus::where('is_active', 1)->get()
            ->keyBy(fn (AttendanceStatus $status) => strtolower((string) $status->name));

        $presentStatusId = optional($attendanceStatuses->get('present'))->id;
        $absentStatusId = optional($attendanceStatuses->get('absent'))->id;

        $drivers = Driver::with(['vehicle.station', 'station'])
            ->whereHas('attendances', function ($query) use ($monthStart, $monthEnd) {
                $query->where('is_active', 1)
                    ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);
            })
            ->withCount([
                'attendances as total_working_days' => function ($query) use ($monthStart, $monthEnd) {
                    $query->where('is_active', 1)
                        ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);
                },
                'attendances as total_present' => function ($query) use ($monthStart, $monthEnd, $presentStatusId) {
                    $query->where('is_active', 1)
                        ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);

                    if ($presentStatusId) {
                        $query->where('status', $presentStatusId);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                },
                'attendances as total_absent' => function ($query) use ($monthStart, $monthEnd, $absentStatusId) {
                    $query->where('is_active', 1)
                        ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);

                    if ($absentStatusId) {
                        $query->where('status', $absentStatusId);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                },
            ])
            ->orderBy('full_name')
            ->get();

        return view('admin.driverAttendances.monthly-index', [
            'drivers' => $drivers,
            'selectedMonth' => $monthDate->format('Y-m'),
            'monthLabel' => $monthDate->format('F Y'),
        ]);
    }

    public function monthlyExportAll(Request $request)
    {
        $monthDate = $this->resolveMonthDate($request->input('month', now()->format('Y-m')));
        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();

        $attendanceStatuses = AttendanceStatus::where('is_active', 1)->get()
            ->keyBy(fn (AttendanceStatus $status) => strtolower((string) $status->name));

        $presentStatusId = optional($attendanceStatuses->get('present'))->id;
        $absentStatusId = optional($attendanceStatuses->get('absent'))->id;

        $drivers = Driver::with(['vehicle.shiftHours', 'vehicle.station', 'station', 'shiftTiming'])
            ->whereHas('attendances', function ($query) use ($monthStart, $monthEnd) {
                $query->where('is_active', 1)
                    ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);
            })
            ->withCount([
                'attendances as total_working_days' => function ($query) use ($monthStart, $monthEnd) {
                    $query->where('is_active', 1)
                        ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);
                },
                'attendances as total_present' => function ($query) use ($monthStart, $monthEnd, $presentStatusId) {
                    $query->where('is_active', 1)
                        ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);

                    if ($presentStatusId) {
                        $query->where('status', $presentStatusId);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                },
                'attendances as total_absent' => function ($query) use ($monthStart, $monthEnd, $absentStatusId) {
                    $query->where('is_active', 1)
                        ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()]);

                    if ($absentStatusId) {
                        $query->where('status', $absentStatusId);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                },
            ])
            ->orderBy('full_name')
            ->get();

        $attendanceRecords = DriversAttendance::with(['attendanceStatus', 'vehicle'])
            ->where('is_active', 1)
            ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->whereIn('driver_id', $drivers->pluck('id'))
            ->orderBy('date')
            ->get()
            ->groupBy('driver_id')
            ->map(fn ($records) => $records->keyBy(fn (DriversAttendance $attendance) => Carbon::parse($attendance->date)->toDateString()));

        $daysInMonth = collect(range(1, $monthEnd->day))->map(function (int $day) use ($monthDate) {
            $date = $monthDate->copy()->day($day);

            return [
                'day_number' => $day,
                'date' => $date->toDateString(),
                'day_name' => $date->format('D'),
                'is_sunday' => $date->isSunday(),
            ];
        });

        $driverSheets = $drivers->values()->map(function (Driver $driver, int $index) use ($monthStart, $monthEnd, $attendanceRecords, $daysInMonth) {
            $calendarRows = $this->buildMonthlyCalendarRows(
                $driver,
                $monthStart,
                $monthEnd,
                $attendanceRecords->get($driver->id, collect())
            );

            $rowsByDate = $calendarRows->keyBy('date');
            $offDaysCount = $daysInMonth->where('is_sunday', true)->count();
            $presentCount = $calendarRows->where('status_key', 'present')->count();
            $absentCount = $calendarRows->where('status_key', 'absent')->count();

            return [
                'serial_no' => $index + 1,
                'driver' => $driver,
                'station' => $driver->station_name,
                'nic' => $driver->cnic_no ?: 'N/A',
                'shift' => $this->resolveDriverShiftLabel($driver),
                'days' => $daysInMonth->map(function (array $dayMeta) use ($rowsByDate) {
                    $row = $rowsByDate->get($dayMeta['date']);
                    $statusKey = $row['status_key'] ?? 'no_record';

                    if ($statusKey !== 'no_record') {
                        return array_merge($dayMeta, [
                            'code' => match ($statusKey) {
                                'present', 'replace' => 'P',
                                'absent' => 'A',
                                'off' => 'Off',
                                default => '',
                            },
                            'is_absent' => $statusKey === 'absent',
                        ]);
                    }

                    if ($dayMeta['is_sunday']) {
                        return array_merge($dayMeta, [
                            'code' => 'Off',
                            'is_absent' => false,
                        ]);
                    }

                    return array_merge($dayMeta, [
                        'code' => '',
                        'is_absent' => false,
                    ]);
                }),
                'present_count' => $presentCount,
                'absent_count' => $absentCount,
                'off_days_count' => $offDaysCount,
                'total_present_days' => $presentCount + $offDaysCount,
                'total_days_in_month' => $daysInMonth->count(),
            ];
        });

        $content = view('admin.driverAttendances.monthly-export-all', [
            'driverSheets' => $driverSheets,
            'monthLabel' => $monthDate->format('F Y'),
            'daysInMonth' => $daysInMonth,
        ])->render();

        $fileName = 'monthly-attendance-all-drivers-' . $monthDate->format('Y-m') . '.xls';

        return response($content, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
        ]);
    }

    public function monthlyShow(Request $request, Driver $driver)
    {
        $monthDate = $this->resolveMonthDate($request->input('month', now()->format('Y-m')));
        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();
        $availableStatuses = ['present', 'absent', 'leave', 'off', 'off day', 'replace', 'no_record'];
        $selectedStatuses = collect($request->input('statuses', $availableStatuses))
            ->map(fn ($status) => strtolower((string) $status))
            ->intersect($availableStatuses)
            ->values()
            ->all();

        $driver->load(['vehicle.station', 'station', 'shiftTiming']);

        $attendanceRecords = DriversAttendance::with(['attendanceStatus', 'vehicle', 'originalDriver', 'replacementDriver'])
            ->where('driver_id', $driver->id)
            ->where('is_active', 1)
            ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->orderBy('date')
            ->get()
            ->keyBy(fn (DriversAttendance $attendance) => Carbon::parse($attendance->date)->toDateString());

        $calendarRows = $this->buildMonthlyCalendarRows($driver, $monthStart, $monthEnd, $attendanceRecords);
        $filteredCalendarRows = $calendarRows->filter(fn (array $row) => in_array($row['status_key'], $selectedStatuses, true))->values();

        return view('admin.driverAttendances.monthly-show', [
            'driver' => $driver,
            'calendarRows' => $filteredCalendarRows,
            'selectedMonth' => $monthDate->format('Y-m'),
            'monthLabel' => $monthDate->format('F Y'),
            'selectedStatuses' => $selectedStatuses,
            'presentDaysCount' => $calendarRows->where('status_key', 'present')->count(),
            'absentDaysCount' => $calendarRows->where('status_key', 'absent')->count(),
            'totalWorkingDays' => $calendarRows->whereNotIn('status_key', ['no_record'])->count(),
        ]);
    }

    public function monthlyExport(Request $request, Driver $driver)
    {
        $monthDate = $this->resolveMonthDate($request->input('month', now()->format('Y-m')));
        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();

        $driver->load(['vehicle.station', 'station', 'shiftTiming']);

        $attendanceRecords = DriversAttendance::with(['attendanceStatus', 'vehicle'])
            ->where('driver_id', $driver->id)
            ->where('is_active', 1)
            ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->orderBy('date')
            ->get()
            ->keyBy(fn (DriversAttendance $attendance) => Carbon::parse($attendance->date)->toDateString());

        $calendarRows = $this->buildMonthlyCalendarRows($driver, $monthStart, $monthEnd, $attendanceRecords);
        $content = view('admin.driverAttendances.monthly-export', [
            'driver' => $driver,
            'calendarRows' => $calendarRows,
            'monthLabel' => $monthDate->format('F Y'),
            'totalWorkingDays' => $calendarRows->whereNotIn('status_key', ['no_record'])->count(),
            'presentDaysCount' => $calendarRows->where('status_key', 'present')->count(),
            'absentDaysCount' => $calendarRows->where('status_key', 'absent')->count(),
        ])->render();

        $fileName = 'monthly-attendance-' . $driver->id . '-' . $monthDate->format('Y-m') . '.xls';

        return response($content, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
        ]);
    }

    public function create(Request $request)
    {
        $stations = Station::where('is_active', 1)
            ->orderBy('area')
            ->get();

        $driver_status = DriverStatus::where('is_active', 1)
            ->orderBy('name')
            ->pluck('name', 'id');

        $includeStatuses = ['Present', 'Absent', 'OFF'];

        $driver_attendance_status = AttendanceStatus::where('is_active', 1)
            ->whereIn('name', $includeStatuses)
            ->orderBy('id')
            ->pluck('name', 'id');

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
            // Every employed driver must stay markable. `is_available` is day-to-day
            // state that syncDriverAvailability() clears whenever a driver is marked
            // Absent/Leave/OFF, so filtering on it here permanently hid those drivers
            // from the next day's sheet. A driver created without an employment
            // status must not be hidden either, hence the null-safe status check.
            ->where(function ($query) {
                $query->whereNull('drivers.driver_status_id')
                    ->orWhereHas('driverStatus', function ($status) {
                        $status->whereRaw('LOWER(TRIM(name)) <> ?', ['left']);
                    });
            })
            ->whereIn('drivers.driver_type', ['regular', 'pool'])
            ->orderByRaw("
                CASE
                    WHEN drivers.driver_type = 'regular' THEN 0
                    ELSE 1
                END
            ")
            ->orderBy('drivers.full_name', 'ASC')
            ->select('drivers.*')
            ->get();

        $poolDriverOptions = $drivers->mapWithKeys(function (Driver $driver) {
            $poolDrivers = optional($driver->vehicle)->poolDrivers
                ?->mapWithKeys(fn (Driver $poolDriver) => [$poolDriver->id => $poolDriver->full_name])
                ?? collect();

            return [$driver->id => $poolDrivers];
        });

        $replaceStatusId = $this->getReplaceStatusId();

        return view('admin.driverAttendances.create', compact('drivers', 'driver_status', 'stations', 'driver_attendance_status', 'poolDriverOptions', 'replaceStatusId'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'date' => ['required', 'date'],
        ]);

        $date = $request->input('date');
        $driverIds = $request->input('driver_id', []);
        $statuses = $request->input('status', []);
        $replacementDriverIds = $request->input('replacement_driver_id', []);
        $replaceStatusId = $this->getReplaceStatusId();

        // A Station Master may only mark drivers (and replacements) of their own stations.
        $stationChecked = [];
        foreach ($driverIds as $i => $id) {
            if (! empty($statuses[$i] ?? null)) {
                $stationChecked['status.' . $i] = $id;
                if (! empty($replacementDriverIds[$i] ?? null)) {
                    $stationChecked['replacement_driver_id.' . $i] = $replacementDriverIds[$i];
                }
            }
        }
        \App\Support\StationAccess::assertDrivers($stationChecked);

        // Guard against a truncated POST. PHP drops every field past
        // max_input_vars without raising anything, which would otherwise save
        // attendance for only part of the selection and look like a success.
        $expectedRows = (int) $request->input('marked_row_count', 0);
        if ($expectedRows > 0 && count($driverIds) < $expectedRows) {
            return back()->withInput()->withErrors([
                'date' => 'Only ' . count($driverIds) . ' of ' . $expectedRows
                    . ' selected drivers reached the server, so nothing was saved. '
                    . 'Mark fewer drivers at a time, or ask your administrator to raise the PHP max_input_vars limit.',
            ]);
        }

        $fieldErrors = [];
        $toInsert = [];

        foreach ($driverIds as $i => $driverId) {
            $statusId = $statuses[$i] ?? null;

            if (empty($statusId)) {
                continue;
            }

            $driverId = (int) $driverId;
            if ($driverId <= 0) {
                continue;
            }

            $driver = Driver::with(['vehicle.poolDrivers'])->find($driverId);
            if (! $driver) {
                continue;
            }

            $isReplacement = $replaceStatusId !== null && (int) $statusId === $replaceStatusId;
            $replacementDriverId = (int) ($replacementDriverIds[$i] ?? 0);
            $attendanceDriverId = $driverId;

            if ($isReplacement) {
                if ($replacementDriverId <= 0) {
                    $fieldErrors['replacement_driver_id.' . $i] = 'Replacement pool driver is required when attendance is Replace.';
                    continue;
                }

                if (! $driver->vehicle) {
                    $fieldErrors['replacement_driver_id.' . $i] = 'This driver does not have a vehicle assigned for replacement.';
                    continue;
                }

                $poolDriverIds = $driver->vehicle->poolDrivers->pluck('id')->map(fn ($id) => (int) $id)->all();
                if (! in_array($replacementDriverId, $poolDriverIds, true)) {
                    $fieldErrors['replacement_driver_id.' . $i] = 'Selected replacement driver is not assigned in the vehicle pool.';
                    continue;
                }

                $replacementDriver = $driver->vehicle->poolDrivers->firstWhere('id', $replacementDriverId);
                if (! $replacementDriver || $replacementDriver->driver_type !== 'pool' || ! $replacementDriver->is_active || ! $replacementDriver->is_available) {
                    $fieldErrors['replacement_driver_id.' . $i] = 'Selected replacement driver is not available.';
                    continue;
                }

                $attendanceDriverId = $replacementDriverId;
            }

            $exists = DriversAttendance::where('date', $date)
                ->where('driver_id', $attendanceDriverId)
                ->where('is_active', 1)
                ->exists();

            if ($exists) {
                $prettyDate = Carbon::parse($date)->format('d-M-Y');
                $fieldErrors[$isReplacement ? 'replacement_driver_id.' . $i : 'status.' . $i] =
                    'Attendance already marked for this driver on ' . $prettyDate . '.';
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

        if (!empty($fieldErrors)) {
            return back()
                ->withInput()
                ->withErrors($fieldErrors);
        }

        DB::transaction(function () use ($toInsert, $date) {
            $changedDriverIds = [];

            foreach ($toInsert as $row) {
                $attendance = DriversAttendance::create($row);
                $changedDriverIds[] = (int) $attendance->driver_id;
                if ($attendance->original_driver_id) {
                    $changedDriverIds[] = (int) $attendance->original_driver_id;
                }
                if ($attendance->replacement_driver_id) {
                    $changedDriverIds[] = (int) $attendance->replacement_driver_id;
                }
                $this->syncDriverAvailability($attendance->driver_id, (int) $attendance->status);
            }

            $this->syncReplacementAssignmentsForDate($date, $changedDriverIds);
        });

        return redirect()->route('driverAttendances.index')->with('success', 'Driver Attendance marked successfully');
    }

    public function edit(DriversAttendance $driverAttendance)
    {
        $includeStatuses = ['Present', 'Absent', 'OFF'];
        $driver_attendance_status = AttendanceStatus::where('is_active', 1)
            ->whereIn('name', $includeStatuses)
            ->orderBy('id')
            ->pluck('name', 'id');
        $replaceStatusId = $this->getReplaceStatusId();

        $driverAttendance->load([
            'driver.shiftTiming',
            'driver.driverStatus',
            'attendanceStatus',
            'vehicle',
            'originalDriver',
            'replacementDriver',
            'vehicle.poolDrivers' => function ($query) {
                $query->where('drivers.is_active', 1)
                    ->where('drivers.is_available', 1)
                    ->orderBy('drivers.full_name');
            },
        ]);

        $poolDriverOptions = optional($driverAttendance->vehicle)->poolDrivers
            ?->mapWithKeys(fn (Driver $poolDriver) => [$poolDriver->id => $poolDriver->full_name])
            ?? collect();

        return view('admin.driverAttendances.edit', compact('driverAttendance', 'driver_attendance_status', 'poolDriverOptions', 'replaceStatusId'));
    }

    public function update(Request $request, DriversAttendance $driverAttendance)
    {
        $validated = $request->validate([
            'date'   => ['required', 'date', 'before_or_equal:today'],
            'status' => ['required', 'exists:attendance_status,id'],
            'replacement_driver_id' => ['nullable', 'integer', 'exists:drivers,id'],
        ]);

        $date = $validated['date'];
        $status = (int) $validated['status'];
        $replacementDriverId = (int) ($validated['replacement_driver_id'] ?? 0);
        $replaceStatusId = $this->getReplaceStatusId();
        $isReplacement = $replaceStatusId !== null && $status === $replaceStatusId;

        if ($isReplacement) {
            \App\Support\StationAccess::assertDrivers(['replacement_driver_id' => $replacementDriverId]);
        }

        $mainDriver = $driverAttendance->originalDriver ?? $driverAttendance->driver;
        $vehicle = $driverAttendance->vehicle ?? $mainDriver?->vehicle;

        if (! $mainDriver) {
            return back()
                ->withInput()
                ->withErrors(['date' => 'The driver for this attendance record no longer exists, so it cannot be updated.']);
        }

        if ($isReplacement) {
            if ($replacementDriverId <= 0) {
                return back()
                    ->withInput()
                    ->withErrors(['replacement_driver_id' => 'Replacement pool driver is required when attendance is Replace.']);
            }

            if (! $vehicle) {
                return back()
                    ->withInput()
                    ->withErrors(['replacement_driver_id' => 'Vehicle is required for a replacement attendance.']);
            }

            $vehicle->loadMissing(['poolDrivers' => function ($query) {
                $query->where('drivers.is_active', 1)
                    ->where('drivers.driver_type', 'pool')
                    ->where('drivers.is_available', 1);
            }]);

            $poolDriverIds = $vehicle->poolDrivers->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (! in_array($replacementDriverId, $poolDriverIds, true)) {
                return back()
                    ->withInput()
                    ->withErrors(['replacement_driver_id' => 'Selected replacement driver is not assigned in the vehicle pool.']);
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
            $prettyDate = Carbon::parse($date)->format('d-M-Y');
            return back()
                ->withInput()
                ->withErrors(['status' => 'Attendance already marked for this driver on ' . $prettyDate . '.']);
        }

        $originalDate = optional($driverAttendance->date)->toDateString() ?? (string) $driverAttendance->date;

        DB::transaction(function () use ($driverAttendance, $date, $status, $originalDate, $attendanceDriverId, $vehicle, $isReplacement, $mainDriver, $replacementDriverId) {
            $driverAttendance->update([
                'date'   => $date,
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
                $this->syncDriverAvailability($changedDriverId, (int) $status);
            }

            $this->syncReplacementAssignmentsForDate($date, $changedDriverIds);

            if ($originalDate && $originalDate !== $date) {
                $this->syncReplacementAssignmentsForDate($originalDate, $changedDriverIds);
            }
        });

        return redirect()->route('driverAttendances.index')
            ->with('success', 'Driver Attendance updated successfully');
    }

    public function show(DriversAttendance $driverAttendance)
    {
        $driverAttendance->load([
            'driver.shiftTiming',
            'driver.driverStatus',
            'attendanceStatus',
            'vehicle',
            'originalDriver',
            'replacementDriver',
        ]);

        $attendanceDate = $driverAttendance->date
            ? Carbon::parse($driverAttendance->date)
            : Carbon::now();
        $attendanceStatusTable = (new AttendanceStatus())->getTable();

        $monthlyAttendanceCounts = DriversAttendance::query()
            ->selectRaw("
                SUM(CASE WHEN LOWER({$attendanceStatusTable}.name) = 'present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN LOWER({$attendanceStatusTable}.name) = 'absent' THEN 1 ELSE 0 END) as absent_count
            ")
            ->join($attendanceStatusTable, "{$attendanceStatusTable}.id", '=', 'drivers_attendances.status')
            ->where('drivers_attendances.driver_id', $driverAttendance->driver_id)
            ->where('drivers_attendances.is_active', 1)
            ->whereYear('drivers_attendances.date', $attendanceDate->year)
            ->whereMonth('drivers_attendances.date', $attendanceDate->month)
            ->first();

        $presentDaysCount = (int) ($monthlyAttendanceCounts->present_count ?? 0);
        $absentDaysCount = (int) ($monthlyAttendanceCounts->absent_count ?? 0);
        $attendanceMonthLabel = $attendanceDate->format('F Y');

        return view('admin.driverAttendances.show', compact(
            'driverAttendance',
            'presentDaysCount',
            'absentDaysCount',
            'attendanceMonthLabel'
        ));
    }

    public function destroy(DriversAttendance $driverAttendance)
    {
        $date = optional($driverAttendance->date)->toDateString() ?? (string) $driverAttendance->date;
        $driverId = (int) $driverAttendance->driver_id;

        $driverAttendance->is_active = 0;
        $driverAttendance->save();
        $this->syncReplacementAssignmentsForDate($date, [$driverId]);
        return redirect()->route('driverAttendances.index')->with('delete_msg', 'Driver Attendance deleted successfully.');
    }

    public function destroyMultiple(Request $request)
    {
        $ids = $request->ids;
        $records = DriversAttendance::whereIn('id', $ids)->get(['id', 'driver_id', 'original_driver_id', 'replacement_driver_id', 'date']);
        DriversAttendance::whereIn('id', $ids)->update(['is_active' => 0]);

        $records
            ->groupBy(fn ($record) => optional($record->date)->toDateString() ?? (string) $record->date)
            ->each(function ($items, $date) {
                $driverIds = $items->flatMap(function ($item) {
                    return [
                        $item->driver_id,
                        $item->original_driver_id,
                        $item->replacement_driver_id,
                    ];
                })->filter()->map(fn ($id) => (int) $id)->all();

                $this->syncReplacementAssignmentsForDate($date, $driverIds);
            });

        return response()->json(['success' => true]);
    }

    /**
     * Moved into DriverAvailabilitySync so the WhatsApp review screen marks
     * attendance exactly the way this screen does. The behaviour is unchanged.
     */
    private function syncDriverAvailability(int $driverId, int $statusId): void
    {
        app(\App\Services\DriverAvailabilitySync::class)->forDriver($driverId, $statusId);
    }

    /**
     * Moved into DriverReplacementSync so the mobile app's API marks attendance
     * exactly the way this screen does. The behaviour is unchanged.
     */
    private function syncReplacementAssignmentsForDate(string $date, array $driverIds): void
    {
        app(\App\Services\DriverReplacementSync::class)->forDate($date, $driverIds);
    }

    private function buildMonthlyCalendarRows(Driver $driver, Carbon $monthStart, Carbon $monthEnd, $attendanceRecords)
    {
        $calendarRows = collect();
        $cursor = $monthStart->copy();

        while ($cursor->lte($monthEnd)) {
            $dateKey = $cursor->toDateString();
            $attendance = $attendanceRecords->get($dateKey);
            $statusName = strtolower(trim((string) optional(optional($attendance)->attendanceStatus)->name));
            $statusKey = $statusName !== '' ? $statusName : 'no_record';
            
            $statusLabel = $attendance?->attendanceStatus?->name ?? 'No Record';
            
            if ($statusKey === 'no_record' && $cursor->isSunday()) {
                $statusLabel = 'Off';
                // keeping statusKey as no_record might break other counts if we want it to literally be counted as off? 
                // Let's keep it off for consistency in the individual driver export.
                $statusKey = 'off';
            }

            $calendarRows->push([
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

        return $calendarRows;
    }

    private function resolveDriverShiftLabel(Driver $driver): string
    {
        $hours = $driver->vehicle?->shiftHours?->hours;
        if ($hours !== null && $hours !== '') {
            $normalizedHours = (string) (int) $hours;

            return $normalizedHours . ' Hours';
        }

        return $driver->vehicle?->shiftHours?->name
            ?? $driver->shiftTiming?->name
            ?? 'N/A';
    }

    private function getReplaceStatusId(): ?int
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
            return Carbon::createFromFormat('Y-m', (string) $month)->startOfMonth();
        } catch (\Throwable) {
            return now()->startOfMonth();
        }
    }
}
