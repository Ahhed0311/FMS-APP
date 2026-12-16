<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceStatus;
use App\Models\Station;
use App\Models\Vehicle;
use App\Models\VehiclesAttendance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Vehicle Attendance for the FMS mobile app.
 *
 * Each action mirrors the portal screen of the same name in
 * Admin\VehiclesAttendanceController: the same queries, the same checks and the
 * same messages.
 */
class VehicleAttendanceController extends Controller
{
    /**
     * Statuses that take a pool (stand-in) vehicle: Under maintanance and
     * Inspection. The portal fixes these ids in the same way.
     */
    private const POOL_STATUS_IDS = [5, 6];

    /** Leave, which the portal never offers for vehicles. */
    private const EXCLUDED_STATUS_ID = 3;

    /** Mirrors index(): attendance between two dates, newest first. */
    public function index(Request $request)
    {
        $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'station_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $fromDate = $request->filled('from_date') ? Carbon::parse($request->from_date) : Carbon::now()->startOfMonth();
        $toDate = $request->filled('to_date') ? Carbon::parse($request->to_date) : Carbon::now();

        $base = VehiclesAttendance::query()
            ->where('vehicles_attendances.is_active', 1)
            ->whereHas('vehicle', function ($query) use ($request) {
                $query->where('is_active', 1);

                if ($request->filled('station_id')) {
                    $query->where('station_id', $request->station_id);
                }

                if ($request->filled('search')) {
                    $query->where('vehicle_no', 'like', '%' . trim($request->search) . '%');
                }
            })
            ->whereBetween('vehicles_attendances.date', [$fromDate->toDateString(), $toDate->toDateString()]);

        $statusCounts = (clone $base)
            ->join('attendance_status', 'attendance_status.id', '=', 'vehicles_attendances.status')
            ->selectRaw('attendance_status.name as name, COUNT(*) as total')
            ->groupBy('attendance_status.name')
            ->pluck('total', 'name')
            ->mapWithKeys(fn ($total, $name) => [strtolower((string) $name) => (int) $total]);

        $page = $base
            ->with(['attendanceStatus', 'vehicle.station', 'vehicle.ibcCenter', 'vehicle.shiftHours', 'pool'])
            ->orderBy('vehicles_attendances.id', 'DESC')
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
            'data' => collect($page->items())->map(fn (VehiclesAttendance $attendance) => $this->attendanceRow($attendance))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            // The Station filter, listed as on the portal's page.
            'stations' => Station::orderBy('area', 'asc')->get(['id', 'area']),
        ]);
    }

    /** Mirrors create(): everything the "Add Vehicle Attendance" sheet shows. */
    public function formData(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $request->input('date', now()->toDateString());

        $vehicles = Vehicle::with(['station', 'shiftHours', 'ibcCenter'])
            ->where('is_active', 1)
            ->orderBy(Station::select('area')->whereColumn('stations.id', 'vehicles.station_id')->limit(1))
            ->orderBy('vehicle_no')
            ->get();

        $stations = $vehicles
            ->filter(fn (Vehicle $vehicle) => $vehicle->station)
            ->map(fn (Vehicle $vehicle) => ['id' => $vehicle->station_id, 'area' => $vehicle->station->area])
            ->unique('id')
            ->sortBy('area')
            ->values();

        $poolVehicles = Vehicle::where('pool_vehicle', 1)->orderBy('vehicle_no')->get(['id', 'vehicle_no']);

        $marked = VehiclesAttendance::with(['attendanceStatus', 'pool'])
            ->where('is_active', 1)
            ->where('date', $date)
            ->get()
            ->keyBy('vehicle_id');

        return response()->json([
            'date' => $date,
            'server_date' => now()->toDateString(),
            'statuses' => $this->offeredStatuses()
                ->reject(fn ($status) => strtolower(trim($status->name)) === 'replace')
                ->values(),
            'pool_status_ids' => self::POOL_STATUS_IDS,
            'stations' => $stations,
            'pool_vehicles' => $poolVehicles,
            'vehicles' => $vehicles->map(function (Vehicle $vehicle) use ($marked) {
                $attendance = $marked->get($vehicle->id);

                return [
                    'id' => $vehicle->id,
                    'vehicle_no' => $vehicle->vehicle_no,
                    'make' => $vehicle->make,
                    'model' => $vehicle->model,
                    'shift' => $vehicle->shiftHours?->name ?? 'N/A',
                    'ibc_center' => $vehicle->ibcCenter?->name ?? 'N/A',
                    'station_id' => $vehicle->station_id,
                    'station' => $vehicle->station?->area ?? 'N/A',
                    'marked' => $attendance ? [
                        'attendance_id' => $attendance->id,
                        'status_id' => (int) $attendance->status,
                        'status_name' => $attendance->attendanceStatus?->name,
                        'pool_vehicle_no' => $attendance->pool?->vehicle_no,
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
            'rows.*.vehicle_id' => ['required', 'integer'],
            'rows.*.status_id' => ['required', 'integer'],
            'rows.*.pool_id' => ['nullable', 'integer'],
        ], [
            'rows.required' => 'Please select attendance for at least one vehicle.',
            'rows.min' => 'Please select attendance for at least one vehicle.',
        ]);

        $date = $request->input('date');
        $rows = array_values($request->input('rows', []));

        // A Station Master may only mark vehicles (and pool vehicles) of their own stations.
        $stationChecked = [];
        foreach ($rows as $i => $row) {
            $stationChecked["rows.$i.vehicle_id"] = $row['vehicle_id'] ?? null;
            $stationChecked["rows.$i.pool_id"] = $row['pool_id'] ?? null;
        }
        \App\Support\StationAccess::assertVehicles($stationChecked);

        $allowedStatusIds = $this->offeredStatuses()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $poolVehicleIds = Vehicle::where('pool_vehicle', 1)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $fieldErrors = [];
        $toInsert = [];
        $seenVehicleIds = [];
        $usedPoolIds = [];

        foreach ($rows as $i => $row) {
            $vehicleId = (int) ($row['vehicle_id'] ?? 0);
            $statusId = (int) ($row['status_id'] ?? 0);
            $poolId = (int) ($row['pool_id'] ?? 0);

            if (! Vehicle::where('id', $vehicleId)->where('is_active', 1)->exists()) {
                $fieldErrors["rows.$i.status_id"] = 'Invalid or inactive vehicle selected.';
                continue;
            }

            if (! in_array($statusId, $allowedStatusIds, true)) {
                $fieldErrors["rows.$i.status_id"] = 'Invalid attendance status selected.';
                continue;
            }

            if (isset($seenVehicleIds[$vehicleId])) {
                $fieldErrors["rows.$i.status_id"] = 'This vehicle is marked more than once in the same save.';
                continue;
            }
            $seenVehicleIds[$vehicleId] = true;

            $exists = VehiclesAttendance::where('date', $date)
                ->where('vehicle_id', $vehicleId)
                ->where('is_active', 1)
                ->exists();

            if ($exists) {
                $fieldErrors["rows.$i.status_id"] = 'Attendance already marked for this vehicle on ' . Carbon::parse($date)->format('d-M-Y') . '.';
                continue;
            }

            $attendanceData = [
                'vehicle_id' => $vehicleId,
                'date' => $date,
                'status' => $statusId,
            ];

            // Same rule as the portal: a pool vehicle only goes with Under
            // maintanance / Inspection, and is dropped for any other status.
            if ($poolId > 0 && in_array($statusId, self::POOL_STATUS_IDS, true)) {
                if (! in_array($poolId, $poolVehicleIds, true)) {
                    $fieldErrors["rows.$i.pool_id"] = 'Selected pool vehicle is not a pool vehicle.';
                    continue;
                }

                // The portal's sheet stops one pool vehicle standing in for two
                // vehicles in the same save; the API keeps that rule.
                if (isset($usedPoolIds[$poolId])) {
                    $fieldErrors["rows.$i.pool_id"] = 'This pool vehicle is already assigned to another vehicle!';
                    continue;
                }
                $usedPoolIds[$poolId] = true;

                $attendanceData['pool_id'] = $poolId;
            }

            $toInsert[] = $attendanceData;
        }

        if (! empty($fieldErrors)) {
            throw ValidationException::withMessages($fieldErrors);
        }

        $ids = [];
        foreach ($toInsert as $row) {
            $ids[] = VehiclesAttendance::create($row)->id;
        }

        return response()->json([
            'message' => 'Vehicle Attendances created successfully.',
            'saved' => count($ids),
            'attendance_ids' => $ids,
        ], 201);
    }

    /** Mirrors show() and the options of edit(). */
    public function show(int $id)
    {
        $attendance = $this->findActive($id);
        $attendance->load(['attendanceStatus', 'vehicle.station', 'vehicle.ibcCenter', 'vehicle.shiftHours', 'pool']);

        return response()->json([
            'data' => $this->attendanceRow($attendance),
            'edit_options' => [
                'statuses' => $this->offeredStatuses(),
                'pool_status_ids' => self::POOL_STATUS_IDS,
                'pool_vehicles' => Vehicle::where('pool_vehicle', 1)->where('is_active', 1)
                    ->orderBy('vehicle_no')->get(['id', 'vehicle_no']),
            ],
            'server_date' => now()->toDateString(),
        ]);
    }

    /** Mirrors update(). */
    public function update(Request $request, int $id)
    {
        $vehicleAttendance = $this->findActive($id);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'status_id' => ['required', 'integer'],
            'pool_id' => ['nullable', 'integer', 'exists:vehicles,id'],
        ]);

        $date = $validated['date'];
        $status = (int) $validated['status_id'];
        $poolId = $validated['pool_id'] ?? null;

        \App\Support\StationAccess::assertVehicles(['pool_id' => $poolId]);

        if (! $this->offeredStatuses()->pluck('id')->map(fn ($id) => (int) $id)->contains($status)) {
            throw ValidationException::withMessages(['status_id' => 'Invalid attendance status selected.']);
        }

        if (! in_array($status, self::POOL_STATUS_IDS, true)) {
            $poolId = null;
        }

        $exists = VehiclesAttendance::where('vehicle_id', $vehicleAttendance->vehicle_id)
            ->where('date', $date)
            ->where('is_active', 1)
            ->where('id', '!=', $vehicleAttendance->id)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['status_id' => 'Attendance already marked for this Vehicle on ' . Carbon::parse($date)->format('d-M-Y') . '.']);
        }

        $vehicleAttendance->update([
            'date' => $date,
            'status' => $status,
            'pool_id' => $poolId,
        ]);

        return response()->json(['message' => 'Vehicle Attendance updated successfully']);
    }

    /** Mirrors destroy(): the record is switched off, not removed. */
    public function destroy(int $id)
    {
        $vehicleAttendance = $this->findActive($id);
        $vehicleAttendance->is_active = 0;
        $vehicleAttendance->save();

        return response()->json(['message' => 'Vehicle Attendances deleted successfully.']);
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

        $vehicles = Vehicle::with(['station', 'shiftHours'])
            ->where('is_active', 1)
            ->whereHas('vehicleAttendances', $inMonth)
            ->withCount([
                'vehicleAttendances as total_working_days' => $inMonth,
                'vehicleAttendances as total_present' => $withStatus($presentStatusId),
                'vehicleAttendances as total_absent' => $withStatus($absentStatusId),
            ])
            ->orderBy('vehicle_no')
            ->get();

        return response()->json([
            'month' => $monthDate->format('Y-m'),
            'month_label' => $monthDate->format('F Y'),
            'vehicles' => $vehicles->map(fn (Vehicle $vehicle) => [
                'id' => $vehicle->id,
                'vehicle_no' => $vehicle->vehicle_no,
                'station' => $vehicle->station?->area ?? 'N/A',
                'shift' => $vehicle->shiftHours?->name ?? 'N/A',
                'total_working_days' => (int) $vehicle->total_working_days,
                'total_present' => (int) $vehicle->total_present,
                'total_absent' => (int) $vehicle->total_absent,
            ])->values(),
        ]);
    }

    /** Mirrors monthlyShow(): one vehicle's month, day by day. */
    public function monthlyShow(Request $request, int $vehicleId)
    {
        $vehicle = Vehicle::with(['station', 'shiftHours'])->find($vehicleId)
            ?? abort(404, 'Vehicle not found.');

        $monthDate = $this->resolveMonthDate($request->input('month'));
        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();

        $records = VehiclesAttendance::with(['attendanceStatus', 'pool'])
            ->where('vehicle_id', $vehicle->id)
            ->where('is_active', 1)
            ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->orderBy('date')
            ->get()
            ->keyBy(fn (VehiclesAttendance $attendance) => Carbon::parse($attendance->date)->toDateString());

        $rows = $this->buildMonthlyVehicleCalendarRows($vehicle, $monthStart, $monthEnd, $records);

        return response()->json([
            'vehicle' => [
                'id' => $vehicle->id,
                'vehicle_no' => $vehicle->vehicle_no,
                'station' => $vehicle->station?->area ?? 'N/A',
                'shift' => $this->shiftLabel($vehicle),
            ],
            'month' => $monthDate->format('Y-m'),
            'month_label' => $monthDate->format('F Y'),
            'summary' => [
                'total_working_days' => $rows->whereNotIn('attendance_status_key', ['no_record'])->count(),
                'present_count' => $rows->where('attendance_status_key', 'present')->count(),
                'absent_count' => $rows->where('attendance_status_key', 'absent')->count(),
            ],
            'status_filters' => [
                ['key' => 'present', 'label' => 'Present'],
                ['key' => 'absent', 'label' => 'Absent'],
                ['key' => 'off', 'label' => 'Off'],
                ['key' => 'replace', 'label' => 'Replace'],
                ['key' => 'no_record', 'label' => 'No Record'],
            ],
            'rows' => $rows->values(),
        ]);
    }

    // ------------------------------------------------------------------

    private function findActive(int $id): VehiclesAttendance
    {
        return VehiclesAttendance::where('is_active', 1)->find($id)
            ?? abort(404, 'This attendance record was not found. It may have been deleted.');
    }

    private function attendanceRow(VehiclesAttendance $attendance): array
    {
        $vehicle = $attendance->vehicle;

        return [
            'id' => $attendance->id,
            'date' => $attendance->date ? Carbon::parse($attendance->date)->toDateString() : null,
            'status' => [
                'id' => (int) $attendance->status,
                'name' => $attendance->attendanceStatus?->name ?? 'N/A',
            ],
            'vehicle_id' => $vehicle?->id,
            'vehicle_no' => $vehicle?->vehicle_no ?? 'N/A',
            'station' => $vehicle?->station?->area ?? 'N/A',
            'shift' => $vehicle?->shiftHours?->name ?? 'N/A',
            'make' => $vehicle?->make ?? 'N/A',
            'ibc_center' => $vehicle?->ibcCenter?->name ?? 'N/A',
            'pool_id' => $attendance->pool_id ? (int) $attendance->pool_id : null,
            'pool_vehicle_no' => $attendance->pool?->vehicle_no,
        ];
    }

    /** Active statuses except Leave, as the portal's create and edit screens list them. */
    private function offeredStatuses()
    {
        return AttendanceStatus::where('is_active', 1)
            ->where('id', '!=', self::EXCLUDED_STATUS_ID)
            ->orderBy('id')
            ->get(['id', 'name']);
    }

    /** Same text as the portal: "12 Hours". */
    private function shiftLabel(Vehicle $vehicle): string
    {
        $hours = $vehicle->shiftHours?->hours;
        if ($hours !== null && $hours !== '') {
            return (string) ((int) $hours) . ' Hours';
        }

        return $vehicle->shiftHours?->name ?? 'N/A';
    }

    private function resolveMonthDate(?string $month): Carbon
    {
        if (! empty($month)) {
            try {
                if (preg_match('/^\d{4}-\d{2}$/', $month)) {
                    return Carbon::createFromFormat('Y-m', $month)->startOfMonth();
                }

                return Carbon::parse($month)->startOfMonth();
            } catch (\Throwable) {
            }
        }

        return now()->startOfMonth();
    }

    /** Same rows as VehiclesAttendanceController::buildMonthlyVehicleCalendarRows(). */
    private function buildMonthlyVehicleCalendarRows(Vehicle $vehicle, Carbon $monthStart, Carbon $monthEnd, $records)
    {
        $rows = collect();
        $cursor = $monthStart->copy();

        while ($cursor->lte($monthEnd)) {
            $dateKey = $cursor->toDateString();
            $attendance = $records->get($dateKey);
            $statusKey = strtolower(trim((string) optional(optional($attendance)->attendanceStatus)->name));
            $statusKey = $statusKey !== '' ? $statusKey : 'no_record';

            $rows->push([
                'date' => $dateKey,
                'day_name' => $cursor->format('l'),
                'station' => $vehicle->station?->area ?? 'N/A',
                'shift' => $this->shiftLabel($vehicle),
                'status_label' => $attendance?->attendanceStatus?->name ?? 'No Record',
                'status_key' => $attendance?->pool ? 'replace' : $statusKey,
                'attendance_status_key' => $statusKey,
                'is_replacement' => (bool) $attendance?->pool,
                'replacement_vehicle' => $attendance?->pool?->vehicle_no,
            ]);

            $cursor->addDay();
        }

        return $rows;
    }
}
