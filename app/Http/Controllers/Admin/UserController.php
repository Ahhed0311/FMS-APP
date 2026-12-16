<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Designation;
use App\Models\Role;
use App\Models\Station;
use App\Models\User;
use App\Models\Warehouse;
use App\Traits\DraftTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * Users of the portal. Each user has exactly one role, and the role's
 * permissions decide what the user can open. Users are never deleted, only
 * deactivated, because other records point at them; login refuses inactive
 * users.
 */
class UserController extends Controller implements HasMiddleware
{
    use DraftTrait;

    public static function middleware(): array
    {
        return [
            'auth',
            // getManagers feeds the warehouse forms, so it needs a login but
            // not the users permission.
            new Middleware('permission:users', except: ['getManagers']),
        ];
    }

    public function index(Request $request)
    {
        $status = $request->query('status', 'active');
        $roleId = $request->query('role_id');

        $users = User::with(['designation', 'role', 'stations'])
            ->when($status === 'active', fn ($q) => $q->where('is_active', 1))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', 0))
            ->when($roleId, fn ($q) => $q->where('role_id', $roleId))
            ->orderBy('name')
            ->get();

        $roles = Role::orderBy('name')->get();

        return view('admin.users.index', compact('users', 'roles', 'status', 'roleId'));
    }

    public function create(Request $request)
    {
        $serial_no = User::GetSerialNumber();
        $draftInfo = $this->getDraftDataForView($request, 'users');

        return view('admin.users.create', compact('serial_no') + $this->formOptions() + $draftInfo);
    }

    public function store(Request $request)
    {
        if ($this->handleDraftSave($request, 'users')) {
            return redirect()->back()->with('success', 'Draft saved successfully!');
        }

        $data = $request->validate($this->rules(), $this->messages());
        $this->requireStationsForStationMaster($data);

        $user = new User();
        $user->serial_no = User::GetSerialNumber();
        $this->fill($user, $data);
        $user->password = Hash::make($data['password']);
        $user->is_active = 1;

        DB::transaction(function () use ($user, $data) {
            $user->save();
            $this->syncStations($user, $data);
        });

        $this->deleteDraftAfterSuccess($request, 'users');

        return redirect()->route('users.index')->with('success', "User '{$user->name}' created successfully.");
    }

    public function show(User $user)
    {
        $user->load(['role', 'designation', 'stations']);

        return view('admin.users.show', compact('user'));
    }

    public function edit(User $user)
    {
        $user->load('stations');

        return view('admin.users.edit', compact('user') + $this->formOptions());
    }

    public function update(Request $request, User $user)
    {
        $data = $request->validate($this->rules($user), $this->messages());
        $this->requireStationsForStationMaster($data);

        // Taking your own role away could lock you out of this screen.
        if ($user->is(Auth::user()) && (int) $data['role_id'] !== (int) $user->role_id) {
            return back()->withInput()->withErrors(['role_id' => 'You cannot change your own role.']);
        }

        $this->fill($user, $data);

        // A blank password keeps the current one.
        if (!empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        DB::transaction(function () use ($user, $data) {
            $user->save();
            $this->syncStations($user, $data);
        });

        return redirect()->route('users.index')->with('success', "User '{$user->name}' updated successfully.");
    }

    public function toggleStatus(User $user)
    {
        if ($user->is(Auth::user())) {
            return back()->with('error', 'You cannot deactivate your own account.');
        }

        $user->is_active = $user->is_active ? 0 : 1;
        $user->save();

        $state = $user->is_active ? 'activated' : 'deactivated';

        return back()->with('success', "User '{$user->name}' {$state}.");
    }

    public function getManagers(Request $request)
    {
        try {
            $type = $request->type;

            if (!$type) {
                return response()->json([
                    'success' => false,
                    'data'    => [],
                    'message' => 'Warehouse type is required'
                ]);
            }

            // Already assigned managers
            $assignedManagerIds = Warehouse::where('type', $type)
                ->whereNotNull('manager_id')
                ->pluck('manager_id');

            // Role mapping
            $roleMap = [
                'master' => 'master-warehouse',
                'sub'    => 'sub-warehouse',
            ];

            if (!isset($roleMap[$type])) {
                return response()->json([
                    'success' => false,
                    'data'    => [],
                    'message' => 'Invalid warehouse type'
                ]);
            }

            $managers = User::whereHas('role', function ($q) use ($roleMap, $type) {
                $q->where('slug', $roleMap[$type]);
            })
                ->whereNotIn('id', $assignedManagerIds)
                ->where('is_active', 1)
                ->pluck('name', 'id');

            return response()->json([
                'success' => true,
                'data'    => $managers,
                'message' => 'Managers fetched successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data'    => [],
                'message' => 'Something went wrong'
            ], 500);
        }
    }

    private function formOptions(): array
    {
        return [
            'roles'       => Role::orderBy('name')->get(),
            'designation' => Designation::where('is_active', 1)->orderBy('designation', 'ASC')->get(),
            'stations'    => Station::where('is_active', 1)->orderBy('area')->get(['id', 'area']),
            'stationMasterRoleId' => $this->stationMasterRoleId(),
        ];
    }

    private function rules(?User $user = null): array
    {
        return [
            'full_name'      => ['required', 'string', 'max:255'],
            'email'          => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'phone'          => ['required', 'string', 'max:12', Rule::unique('users', 'phone')->ignore($user)],
            'role_id'        => ['required', 'exists:roles,id'],
            'designation_id' => ['required', 'exists:designation,id'],
            'address'        => ['required', 'string', 'max:255'],
            'password'       => [$user ? 'nullable' : 'required', 'string', 'min:6', 'confirmed'],
            // Only used for the Station Master role (see requireStationsForStationMaster).
            'station_ids'    => ['nullable', 'array'],
            'station_ids.*'  => ['integer', Rule::exists('stations', 'id')->where('is_active', 1)],
        ];
    }

    private function messages(): array
    {
        return [
            'full_name.required'      => 'Full Name is required',
            'email.required'          => 'Email is required',
            'email.unique'            => 'This email is already used by another user',
            'phone.required'          => 'Phone is required',
            'phone.unique'            => 'This phone is already used by another user',
            'role_id.required'        => 'Role is required',
            'designation_id.required' => 'Designation is required',
            'address.required'        => 'Address is required',
            'password.required'       => 'Password is required',
            'password.confirmed'      => 'Password confirmation does not match',
            'station_ids.*.exists'    => 'Select stations from the list',
        ];
    }

    private function stationMasterRoleId(): ?int
    {
        $id = Role::where('slug', 'station-master')->value('id');

        return $id === null ? null : (int) $id;
    }

    private function isStationMasterRole($roleId): bool
    {
        $stationMasterRoleId = $this->stationMasterRoleId();

        return $stationMasterRoleId !== null && (int) $roleId === $stationMasterRoleId;
    }

    /** A Station Master needs at least one station; only they use stations. */
    private function requireStationsForStationMaster(array $data): void
    {
        if ($this->isStationMasterRole($data['role_id']) && empty($data['station_ids'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'station_ids' => 'Select at least one station for a Station Master.',
            ]);
        }
    }

    /** Saves the user's stations: the chosen ones for a Station Master, none for any other role. */
    private function syncStations(User $user, array $data): void
    {
        $stationIds = $this->isStationMasterRole($data['role_id'])
            ? collect($data['station_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all()
            : [];

        $user->stations()->sync($stationIds);
        $user->forgetAssignedStationIds();
    }

    /** Copies the validated form fields onto the user (not password or status). */
    private function fill(User $user, array $data): void
    {
        $user->name           = $data['full_name'];
        $user->email          = $data['email'];
        $user->phone          = $data['phone'];
        $user->role_id        = $data['role_id'];
        $user->designation_id = $data['designation_id'];
        $user->address        = $data['address'];
    }
}
