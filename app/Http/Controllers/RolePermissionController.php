<?php

namespace App\Http\Controllers;

use App\Models\Module;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which modules and sub-modules a role can open. Each sub-module is one
 * permission; ticking it here adds a row to role_permissions.
 *
 * Some permissions are locked on, so a save can never lock people out:
 * every role keeps Dashboard (where login lands), and the Admin role keeps
 * Users, Roles and Role Permissions (all of User Management).
 *
 * Served under /admin; the routes require the "role_permissions" permission.
 */
class RolePermissionController extends Controller
{
    public function edit(Role $role)
    {
        $modules = Module::topLevel()
            ->with(['children' => fn ($q) => $q->whereHas('permission'), 'children.permission'])
            ->get()
            ->filter(fn ($module) => $module->children->isNotEmpty());

        $granted = $role->permissions()->pluck('permissions.id')->all();
        $locked = $this->lockedIds($role);
        $roles = Role::orderBy('name')->get(['id', 'name']);

        return view('admin.permissions.edit', compact('role', 'roles', 'modules', 'granted', 'locked'));
    }

    public function update(Request $request, Role $role)
    {
        $data = $request->validate([
            'permissions'   => ['nullable', 'array'],
            'permissions.*' => ['integer', 'distinct', 'exists:permissions,id'],
        ]);

        $ids = collect($data['permissions'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->merge($this->lockedIds($role))
            ->unique()
            ->values()
            ->all();

        DB::transaction(fn () => $role->permissions()->syncWithPivotValues($ids, [
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        return redirect()->route('admin.role-permissions.edit', $role)
            ->with('success', "Permissions for '{$role->name}' saved: " . count($ids) . ' sub-modules.');
    }

    /** Permission ids this role always keeps. */
    private function lockedIds(Role $role): array
    {
        $labels = ['dashboard'];

        // Admins must never lose User Management.
        if ($role->slug === 'admin') {
            array_push($labels, 'users', 'roles', 'role_permissions');
        }

        return Permission::whereIn('label', $labels)->pluck('id')->all();
    }
}
