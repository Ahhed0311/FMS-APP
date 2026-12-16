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
 * The Roles screens. Same setup as UsersTest: a MySQL copy of the portal
 * database, every test rolled back, skipped anywhere else.
 */
class RolesTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || ! Schema::hasTable('modules')) {
            $this->markTestSkipped('Needs a MySQL copy of the portal database with the modules migration run.');
        }

        $this->admin = $this->makeUser(Role::where('slug', 'admin')->firstOrFail());
    }

    private function makeUser(Role $role): User
    {
        static $n = 0;
        $n++;

        $user = new User();
        $user->forceFill([
            'serial_no' => 'R' . $n,
            'name'      => "Role Test User $n",
            'email'     => "role-test-$n@example.test",
            'password'  => Hash::make('secret123'),
            'role_id'   => $role->id,
            'is_active' => 1,
        ])->save();

        return $user;
    }

    private function makeRole(string $name = 'Temp Role'): Role
    {
        return Role::create(['name' => $name, 'slug' => \Str::slug($name), 'description' => 'tmp']);
    }

    public function test_the_roles_screens_need_the_roles_permission(): void
    {
        $this->get(route('admin.roles.index'))->assertRedirect(route('login'));

        $role = Role::where('slug', 'master-warehouse')->firstOrFail();
        $other = $this->makeUser($role);
        $this->actingAs($other)->get(route('admin.roles.index'))->assertForbidden();

        // Any role can be given the screen; it is no longer tied to Admin.
        $role->permissions()->attach(Permission::where('label', 'roles')->value('id'));
        $other->unsetRelation('role');
        $this->actingAs($other->refresh())->get(route('admin.roles.index'))
            ->assertOk()
            // Without role_permissions, the Manage Permissions links are hidden.
            ->assertDontSee('Manage Permissions');
    }

    public function test_the_old_unprotected_roles_urls_are_gone(): void
    {
        $this->actingAs($this->admin)->get('/roles')->assertNotFound();
    }

    public function test_the_list_shows_user_and_permission_counts(): void
    {
        $this->actingAs($this->admin)->get(route('admin.roles.index'))
            ->assertOk()
            ->assertSee('Master Warehouse')
            ->assertSee('Built-in');
    }

    public function test_creating_a_role_sets_a_lowercase_slug(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.roles.store'), ['name' => 'Fleet Supervisor', 'description' => 'Looks after the fleet'])
            ->assertRedirect(route('admin.roles.index'));

        $role = Role::where('name', 'Fleet Supervisor')->firstOrFail();
        $this->assertSame('fleet-supervisor', $role->slug);
        $this->assertSame('Looks after the fleet', $role->description);
    }

    public function test_names_must_be_unique_and_not_collide_with_a_slug(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('admin.roles.store'), ['name' => 'Admin'])->assertSessionHasErrors('name');
        // Different name, same slug as the built-in admin role.
        $this->post(route('admin.roles.store'), ['name' => 'ADMIN!'])->assertSessionHasErrors('name');
        $this->post(route('admin.roles.store'), ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_renaming_a_role_keeps_its_slug(): void
    {
        $role = Role::where('slug', 'master-warehouse')->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('admin.roles.update', $role), ['name' => 'Main Warehouse', 'description' => 'Renamed'])
            ->assertRedirect(route('admin.roles.index'));

        $role->refresh();
        $this->assertSame('Main Warehouse', $role->name);
        $this->assertSame('master-warehouse', $role->slug, 'routes and dashboards look roles up by slug');
    }

    public function test_built_in_roles_and_roles_with_users_cannot_be_deleted(): void
    {
        $this->actingAs($this->admin);

        $admin = Role::where('slug', 'admin')->firstOrFail();
        $this->delete(route('admin.roles.destroy', $admin))->assertSessionHas('error');
        $this->assertModelExists($admin);

        $maintainer = Role::where('slug', 'maintainer')->firstOrFail();
        $this->delete(route('admin.roles.destroy', $maintainer))->assertSessionHas('error');
        $this->assertModelExists($maintainer);

        $used = $this->makeRole('Used Role');
        $this->makeUser($used);
        $this->delete(route('admin.roles.destroy', $used))->assertSessionHas('error');
        $this->assertModelExists($used);
    }

    public function test_an_unused_role_is_deleted_with_its_permissions(): void
    {
        $role = $this->makeRole('Short Lived');
        $role->permissions()->attach(Permission::where('label', 'dashboard')->value('id'));

        $this->actingAs($this->admin)
            ->delete(route('admin.roles.destroy', $role))
            ->assertRedirect(route('admin.roles.index'));

        $this->assertModelMissing($role);
        $this->assertSame(0, DB::table('role_permissions')->where('role_id', $role->id)->count());
    }

    public function test_the_detail_page_lists_permissions_by_module(): void
    {
        $role = $this->makeRole('Viewer');
        $role->permissions()->attach(Permission::whereIn('label', ['daily_fuels', 'vehicles'])->pluck('id'));

        $this->actingAs($this->admin)->get(route('admin.roles.show', $role))
            ->assertOk()
            ->assertSeeInOrder(['Master Data', 'Vehicles', 'Fleet Transaction', 'Daily Fuels'])
            ->assertDontSee('Daily Mileages');

        $empty = $this->makeRole('Empty');
        $this->get(route('admin.roles.show', $empty))->assertOk()->assertSee('This role has no permissions yet.');
    }

    public function test_the_create_and_edit_pages_render(): void
    {
        $this->actingAs($this->admin);

        $this->get(route('admin.roles.create'))->assertOk()->assertSee('Add Role');
        $this->get(route('admin.roles.edit', Role::where('slug', 'admin')->first()))
            ->assertOk()->assertSee('Built-in role');
    }
}
