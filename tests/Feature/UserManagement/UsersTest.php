<?php

namespace Tests\Feature\UserManagement;

use App\Models\Designation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Users screens. Like the mobile API tests, these need the portal's real
 * tables, which the project's migrations cannot build from scratch, so they
 * run against a MySQL copy of the portal database and skip elsewhere. Every
 * test is rolled back. Never point them at the live database.
 */
class UsersTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private Role $adminRole;

    private Role $otherRole;

    private int $designationId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || ! Schema::hasTable('modules')) {
            $this->markTestSkipped('Needs a MySQL copy of the portal database with the modules migration run.');
        }

        $this->adminRole = Role::where('slug', 'admin')->firstOrFail();
        $this->otherRole = Role::where('slug', '!=', 'admin')->firstOrFail();
        $this->designationId = Designation::where('is_active', 1)->value('id');

        $this->admin = $this->makeUser(['role_id' => $this->adminRole->id]);
    }

    private function makeUser(array $attributes = []): User
    {
        static $n = 0;
        $n++;

        $user = new User();
        $user->forceFill($attributes + [
            'serial_no'      => 'T' . $n,
            'name'           => "Test User $n",
            'email'          => "test-user-$n@example.test",
            'phone'          => '0399-00000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'password'       => Hash::make('secret123'),
            'role_id'        => $this->otherRole->id,
            'designation_id' => $this->designationId,
            'address'        => 'Somewhere',
            'is_active'      => 1,
        ])->save();

        return $user;
    }

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'full_name'             => 'New Person',
            'email'                 => 'new.person@example.test',
            'phone'                 => '0399-1234567',
            'role_id'               => $this->otherRole->id,
            'designation_id'        => $this->designationId,
            'address'               => 'Main Road',
            'password'              => 'secret123',
            'password_confirmation' => 'secret123',
        ];
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('users.index'))->assertRedirect(route('login'));
        $this->get(route('users.getmanagers'))->assertRedirect(route('login'));
    }

    public function test_a_role_without_the_users_permission_is_refused(): void
    {
        $this->assertFalse($this->otherRole->permissions->contains('label', 'users'));

        $this->actingAs($this->makeUser())->get(route('users.index'))->assertForbidden();
    }

    public function test_the_list_filters_by_status_and_role(): void
    {
        $inactive = $this->makeUser(['is_active' => 0, 'name' => 'Sleeping Sam']);

        $this->actingAs($this->admin);

        $this->get(route('users.index'))->assertOk()->assertDontSee('Sleeping Sam');
        $this->get(route('users.index', ['status' => 'inactive']))->assertOk()->assertSee('Sleeping Sam');
        $this->get(route('users.index', ['status' => 'all', 'role_id' => $this->adminRole->id]))
            ->assertOk()->assertDontSee('Sleeping Sam')->assertSee($this->admin->name);
    }

    public function test_an_admin_creates_a_user_with_a_role(): void
    {
        $this->actingAs($this->admin)
            ->post(route('users.store'), $this->form())
            ->assertRedirect(route('users.index'));

        $user = User::where('email', 'new.person@example.test')->firstOrFail();
        $this->assertSame($this->otherRole->id, (int) $user->role_id);
        $this->assertSame(1, (int) $user->is_active);
        $this->assertNotEmpty($user->serial_no);
        $this->assertTrue(Hash::check('secret123', $user->password));
    }

    public function test_creating_checks_required_and_unique_fields(): void
    {
        $this->actingAs($this->admin)
            ->post(route('users.store'), $this->form([
                'full_name' => '',
                'email'     => $this->admin->email,
                'role_id'   => 999999,
                'password_confirmation' => 'different',
            ]))
            ->assertSessionHasErrors(['full_name', 'email', 'role_id', 'password']);
    }

    public function test_editing_without_a_password_keeps_the_old_one(): void
    {
        $user = $this->makeUser(['country_id' => 1, 'city_id' => 1]);
        $oldHash = $user->password;

        $this->actingAs($this->admin)
            ->put(route('users.update', $user), $this->form([
                'full_name' => 'Renamed',
                'email'     => $user->email,
                'phone'     => $user->phone,
                'password'  => '',
                'password_confirmation' => '',
            ]))
            ->assertRedirect(route('users.index'));

        $user->refresh();
        $this->assertSame('Renamed', $user->name);
        $this->assertSame($oldHash, $user->password);
        $this->assertSame(1, (int) $user->country_id, 'country is not on the form, so it must not be cleared');
        $this->assertSame(1, (int) $user->city_id);
    }

    public function test_editing_with_a_password_changes_it(): void
    {
        $user = $this->makeUser();

        $this->actingAs($this->admin)
            ->put(route('users.update', $user), $this->form([
                'email' => $user->email,
                'phone' => $user->phone,
                'password' => 'brandnew1',
                'password_confirmation' => 'brandnew1',
            ]))
            ->assertRedirect(route('users.index'));

        $this->assertTrue(Hash::check('brandnew1', $user->refresh()->password));
    }

    public function test_you_cannot_change_your_own_role(): void
    {
        $this->actingAs($this->admin)
            ->put(route('users.update', $this->admin), $this->form([
                'email'   => $this->admin->email,
                'phone'   => $this->admin->phone,
                'role_id' => $this->otherRole->id,
            ]))
            ->assertSessionHasErrors('role_id');

        $this->assertSame($this->adminRole->id, (int) $this->admin->refresh()->role_id);
    }

    public function test_users_are_deactivated_and_activated_but_not_yourself(): void
    {
        $user = $this->makeUser();
        $this->actingAs($this->admin);

        $this->patch(route('users.toggle-status', $user))->assertSessionHas('success');
        $this->assertSame(0, (int) $user->refresh()->is_active);

        $this->patch(route('users.toggle-status', $user))->assertSessionHas('success');
        $this->assertSame(1, (int) $user->refresh()->is_active);

        $this->patch(route('users.toggle-status', $this->admin))->assertSessionHas('error');
        $this->assertSame(1, (int) $this->admin->refresh()->is_active);
    }

    public function test_the_detail_create_and_edit_pages_render(): void
    {
        $noDesignation = $this->makeUser(['designation_id' => null]);
        $this->actingAs($this->admin);

        $this->get(route('users.show', $noDesignation))->assertOk()->assertSee($noDesignation->name);
        $this->get(route('users.create'))->assertOk()->assertSee('Add User');
        $this->get(route('users.edit', $noDesignation))->assertOk()->assertSee('leave blank to keep the current one');
    }
}
