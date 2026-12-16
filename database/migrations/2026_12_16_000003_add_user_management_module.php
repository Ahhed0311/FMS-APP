<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives User Management its own module on the Role Permissions screen:
 * Users and Roles move out of General, and a new Role Permissions sub-module
 * (permission "role_permissions") is added.
 *
 * These screens used to be open to the Admin role by role alone. They are now
 * opened by permission, so Admin is granted roles and role_permissions here
 * and keeps exactly the access it had.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // Make room right after Dashboard.
        DB::table('modules')->whereNull('parent_id')->where('sort_order', '>=', 2)->increment('sort_order');

        $moduleId = DB::table('modules')->insertGetId([
            'name' => 'User Management', 'parent_id' => null, 'sort_order' => 2,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        // Move Users and Roles in.
        foreach (['users' => 1, 'roles' => 2] as $label => $order) {
            $subId = DB::table('permissions')->where('label', $label)->value('module_id');
            DB::table('modules')->where('id', $subId)
                ->update(['parent_id' => $moduleId, 'sort_order' => $order, 'updated_at' => $now]);
        }

        // New Role Permissions sub-module and permission.
        $subId = DB::table('modules')->insertGetId([
            'name' => 'Role Permissions', 'parent_id' => $moduleId, 'sort_order' => 3,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $permissionId = DB::table('permissions')->where('label', 'role_permissions')->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => 'role permissions', 'label' => 'role_permissions',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        DB::table('permissions')->where('id', $permissionId)->update(['module_id' => $subId]);

        $this->renumberGeneral();

        // Admin keeps access to the screens it could already open.
        $adminId = DB::table('roles')->where('slug', 'admin')->value('id');
        if ($adminId) {
            foreach (DB::table('permissions')->whereIn('label', ['roles', 'role_permissions'])->pluck('id') as $id) {
                $exists = DB::table('role_permissions')->where('role_id', $adminId)->where('permission_id', $id)->exists();
                if (!$exists) {
                    DB::table('role_permissions')->insert([
                        'role_id' => $adminId, 'permission_id' => $id, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    /**
     * Puts Users and Roles back under General and removes Role Permissions.
     * Admin keeps the roles permission it was given (harmless on its own).
     */
    public function down(): void
    {
        $now = now();
        $generalId = DB::table('modules')->whereNull('parent_id')->where('name', 'General')->value('id');
        $moduleId = DB::table('modules')->whereNull('parent_id')->where('name', 'User Management')->value('id');

        foreach (['users' => 1, 'roles' => 2] as $label => $order) {
            $subId = DB::table('permissions')->where('label', $label)->value('module_id');
            DB::table('modules')->where('id', $subId)
                ->update(['parent_id' => $generalId, 'sort_order' => $order, 'updated_at' => $now]);
        }

        $permissionId = DB::table('permissions')->where('label', 'role_permissions')->value('id');
        if ($permissionId) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
        DB::table('modules')->where('parent_id', $moduleId)->delete();
        DB::table('modules')->where('id', $moduleId)->delete();

        DB::table('modules')->whereNull('parent_id')->where('sort_order', '>', 2)->decrement('sort_order');
        $this->renumberGeneral(['users', 'roles']);
    }

    /** Numbers General's sub-modules 1..n, with $first (by permission label) leading. */
    private function renumberGeneral(array $first = []): void
    {
        $generalId = DB::table('modules')->whereNull('parent_id')->where('name', 'General')->value('id');
        $subs = DB::table('modules')->where('parent_id', $generalId)->orderBy('sort_order')->pluck('id')->all();
        $leading = DB::table('permissions')->whereIn('label', $first)->pluck('module_id')->all();
        $ordered = array_merge(array_values(array_intersect($leading, $subs)), array_values(array_diff($subs, $leading)));

        foreach ($ordered as $i => $id) {
            DB::table('modules')->where('id', $id)->update(['sort_order' => $i + 1]);
        }
    }
};
