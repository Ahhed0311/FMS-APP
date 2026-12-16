<?php

namespace Tests\Feature\MobileApi;

use App\Models\MobileApiToken;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Signing in to the mobile app. See MobileApiTestCase for how these run.
 */
class AuthApiTest extends MobileApiTestCase
{
    public function test_sign_in_uses_the_portal_password_and_returns_a_working_token(): void
    {
        $user = $this->userWithPassword('pass-1234', roleId: 1);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Invalid login credentials or account is inactive.');

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'pass-1234',
            'device_name' => 'Test phone',
        ])->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('permissions.driver_attendances', true)
            ->assertJsonPath('permissions.vehicle_attendances', true)
            ->json('token');

        // Only a hash is kept.
        $this->assertNull(MobileApiToken::where('token', $token)->first());
        $this->assertNotNull(MobileApiToken::findByPlainText($token));

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email', $user->email);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_inactive_accounts_and_expired_tokens_are_turned_away(): void
    {
        $user = $this->userWithPassword('pass-1234', roleId: 1);
        [$record, $token] = MobileApiToken::issue($user);

        $record->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/driver-attendances')->assertUnauthorized();

        $record->forceFill(['expires_at' => now()->addDay()])->save();
        $user->forceFill(['is_active' => 0])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/driver-attendances')->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'pass-1234'])
            ->assertStatus(422);
    }

    public function test_each_module_needs_the_same_permission_as_on_the_portal(): void
    {
        // A role with neither attendance permission (the portal's Maintainer).
        $roleId = \App\Models\Role::whereDoesntHave('permissions', fn ($q) => $q->whereIn('label', ['driver_attendances', 'vehicle_attendances']))
            ->value('id');
        if (! $roleId) {
            $this->markTestSkipped('Every role in this database has attendance access.');
        }

        $user = $this->userWithPassword('pass-1234', roleId: $roleId);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'pass-1234'])
            ->assertForbidden();

        [, $token] = MobileApiToken::issue($user);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/driver-attendances')->assertForbidden()->assertJsonStructure(['message']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/vehicle-attendances/form-data')->assertForbidden();
    }

    private function userWithPassword(string $password, int $roleId): User
    {
        $user = new User();
        $user->forceFill([
            'serial_no' => 'TEST',
            'name' => 'Mobile Test',
            'email' => 'mobile-test-' . uniqid() . '@example.test',
            'password' => Hash::make($password),
            'is_active' => 1,
            'role_id' => $roleId,
        ])->save();

        return $user;
    }
}
