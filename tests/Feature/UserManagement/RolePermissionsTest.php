<?php

namespace Tests\Feature\UserManagement;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Role Permissions screen. Same setup as UsersTest: a MySQL copy of the
 * portal database, every test rolled back, skipped anywhere else.
 */
class RolePermissionsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || ! Schema::hasTable('modules')) {
            $this->markTestSkipped('Needs a MySQL copy of the portal database with the modules migration run.');
        }

        $this->adminRole = Role::where('slug', 'admin')->firstOrFail();
        $this->admin = $this->makeUser($this->adminRole);
    }

    private function makeUser(Role $role): User
    {
        static $n = 0;
        $n++;

        $user = new User();
        $user->forceFill([
            'serial_no' => 'P' . $n,
            'name'      => "Perm Test User $n",
            'email'     => "perm-test-$n@example.test",
            'password'  => Hash::make('secret123'),
            'role_id'   => $role->id,
            'is_active' => 1,
        ])->save();

        return $user;
    }

    private function ids(array $labels): array
    {
        return Permission::whereIn('label', $labels)->pluck('id')->all();
    }

    private function labelsOf(Role $role): array
    {
        return $role->permissions()->pluck('label')->sort()->values()->all();
    }

    public function test_the_screen_needs_the_role_permissions_permission(): void
    {
        $role = Role::where('slug', 'maintainer')->firstOrFail();
        $member = $this->makeUser($role);

        $this->get(route('admin.role-permissions.edit', $role))->assertRedirect(route('login'));
        $this->actingAs($member)->get(route('admin.role-permissions.edit', $role))->assertForbidden();
        $this->put(route('admin.role-permissions.update', $role), ['permissions' => []])->assertForbidden();

        $role->permissions()->attach($this->ids(['role_permissions']));
        $member->unsetRelation('role');
        $this->actingAs($member->refresh())->get(route('admin.role-permissions.edit', $role))->assertOk();
    }

    public function test_user_management_is_its_own_module_on_the_screen(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.role-permissions.edit', $this->adminRole))
            ->assertOk()
            ->assertSeeInOrder(['Dashboard', 'User Management', 'Users', 'Roles', 'Role Permissions', 'Drafts', 'General', 'Cities']);
    }

    public function test_the_screen_lists_every_module_and_ticks_what_the_role_has(): void
    {
        $role = Role::where('slug', 'maintainer')->firstOrFail();

        $html = $this->actingAs($this->admin)
            ->get(route('admin.role-permissions.edit', $role))
            ->assertOk()
            ->assertSeeInOrder(['Dashboard', 'General', 'Fleet Transaction', 'Attendance'])
            // The six that the old config-driven screen left out.
            ->assertSee('Client Invoices')->assertSee('WhatsApp Attendance')->assertSee('Vehicle Maintenance Configurations')
            ->getContent();

        $dashboard = $this->ids(['dashboard'])[0];
        $vehicles = $this->ids(['vehicles'])[0];
        $this->assertMatchesRegularExpression('/id="perm-' . $dashboard . '"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="perm-' . $vehicles . '"[^>]*checked/', $html);
    }

    public function test_saving_replaces_the_roles_permissions(): void
    {
        $role = Role::where('slug', 'maintainer')->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('admin.role-permissions.update', $role), ['permissions' => $this->ids(['vehicles', 'daily_fuels'])])
            ->assertRedirect(route('admin.role-permissions.edit', $role))
            ->assertSessionHas('success');

        // Dashboard is kept even though it was not sent.
        $this->assertSame(['daily_fuels', 'dashboard', 'vehicles'], $this->labelsOf($role));

        $this->put(route('admin.role-permissions.update', $role), ['permissions' => $this->ids(['drivers'])]);
        $this->assertSame(['dashboard', 'drivers'], $this->labelsOf($role));
    }

    public function test_clearing_everything_keeps_only_the_locked_permissions(): void
    {
        $role = Role::where('slug', 'sub-warehouse')->firstOrFail();

        $this->actingAs($this->admin)->put(route('admin.role-permissions.update', $role), []);
        $this->assertSame(['dashboard'], $this->labelsOf($role));

        $this->put(route('admin.role-permissions.update', $this->adminRole), ['permissions' => []]);
        $this->assertSame(
            ['dashboard', 'role_permissions', 'roles', 'users'],
            $this->labelsOf($this->adminRole),
            'admins must keep all of user management'
        );
    }

    public function test_a_new_permission_takes_effect_for_the_roles_users(): void
    {
        $role = Role::where('slug', 'maintainer')->firstOrFail();
        $member = $this->makeUser($role);
        $this->assertFalse($member->hasPermission('users'));

        $this->actingAs($this->admin)
            ->put(route('admin.role-permissions.update', $role), ['permissions' => $this->ids(['users'])]);

        $member->unsetRelation('role');
        $this->assertTrue($member->refresh()->hasPermission('users'));
        $this->actingAs($member)->get(route('users.index'))->assertOk();
    }

    public function test_unknown_permission_ids_are_rejected_and_nothing_changes(): void
    {
        $role = Role::where('slug', 'maintainer')->firstOrFail();
        $before = $this->labelsOf($role);

        $this->actingAs($this->admin)
            ->put(route('admin.role-permissions.update', $role), ['permissions' => [999999]])
            ->assertSessionHasErrors('permissions.0');

        $this->assertSame($before, $this->labelsOf($role));
    }
}
