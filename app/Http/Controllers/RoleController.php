<?php

namespace App\Http\Controllers;

use App\Models\Module;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Roles. Each user has one role; the role's permissions (set on the Role
 * Permissions screen) decide what its users can open.
 *
 * A role's slug is its key in code (role:admin routes, dashboards, warehouse
 * screens), so it is set once when the role is created and never changed by
 * renaming. The roles the code relies on cannot be deleted.
 *
 * Served under /admin; the routes require the "roles" permission.
 */
class RoleController extends Controller
{
    public function index()
    {
        $roles = Role::withCount(['users', 'permissions'])->orderBy('name')->get();

        return view('admin.roles.index', compact('roles'));
    }

    public function create()
    {
        return view('admin.roles.create');
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules(), $this->messages());

        $slug = Str::slug($data['name']);
        if ($slug === '' || Role::where('slug', $slug)->exists()) {
            return back()->withInput()->withErrors(['name' => 'This name is too close to an existing role. Choose another name.']);
        }

        $role = Role::create([
            'name'        => trim($data['name']),
            'slug'        => $slug,
            'description' => $data['description'] ?? null,
        ]);

        return redirect()->route('admin.roles.index')
            ->with('success', "Role '{$role->name}' created. Now set its permissions.");
    }

    public function show(Role $role)
    {
        $role->loadCount('users');
        $granted = $role->permissions()->pluck('permissions.id')->all();

        // Only the modules where this role has at least one sub-module.
        $modules = Module::topLevel()->with('children.permission')->get()
            ->map(function ($module) use ($granted) {
                $module->grantedChildren = $module->children
                    ->filter(fn ($sub) => $sub->permission && in_array($sub->permission->id, $granted));

                return $module;
            })
            ->filter(fn ($module) => $module->grantedChildren->isNotEmpty());

        return view('admin.roles.show', compact('role', 'modules'));
    }

    public function edit(Role $role)
    {
        return view('admin.roles.edit', compact('role'));
    }

    public function update(Request $request, Role $role)
    {
        $data = $request->validate($this->rules($role), $this->messages());

        // The slug is deliberately left alone: see the class comment.
        $role->update([
            'name'        => trim($data['name']),
            'description' => $data['description'] ?? null,
        ]);

        return redirect()->route('admin.roles.index')
            ->with('success', "Role '{$role->name}' updated.");
    }

    public function destroy(Role $role)
    {
        if ($role->isSystem()) {
            return back()->with('error', "'{$role->name}' is a built-in role and cannot be deleted.");
        }

        if ($role->users()->exists()) {
            return back()->with('error', "'{$role->name}' is still assigned to users. Move them to another role first.");
        }

        $name = $role->name;
        $role->permissions()->detach();
        $role->delete();

        return redirect()->route('admin.roles.index')->with('success', "Role '{$name}' deleted.");
    }

    private function rules(?Role $role = null): array
    {
        return [
            'name'        => ['required', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($role)],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function messages(): array
    {
        return [
            'name.required' => 'Role name is required',
            'name.unique'   => 'A role with this name already exists',
        ];
    }
}
