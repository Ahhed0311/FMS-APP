<?php

namespace Tests\Feature\MobileApi;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** Station Master: attendance only, on the portal and through the app API. */
class StationMasterTest extends MobileApiTestCase
{
    private User $sm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sm = User::where('email', 'stationmaster@fms.com')->first()
            ?? $this->markTestSkipped('Run create_station_master.php first.');
        $this->app['auth']->forgetGuards();
        auth()->logout();
    }

    public function test_portal_login_lands_on_attendance(): void
    {
        $this->post('/login', ['email' => 'stationmaster@fms.com', 'password' => 'Station@123'])
            ->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertRedirect(route('driverAttendances.index'));
    }

    public function test_attendance_pages_open_and_sidebar_shows_only_attendance(): void
    {
        $this->actingAs($this->sm);
        $html = $this->get('/driverAttendances')->assertOk()->getContent();
        $this->get('/vehicleAttendances')->assertOk();
        $this->get('/driverAttendances/monthly')->assertOk();
        $this->get('/vehicleAttendances/monthly')->assertOk();
        $this->get('/driverAttendances/create')->assertOk();
        $this->get('/vehicleAttendances/create')->assertOk();

        $this->assertStringContainsString('Driver', $html);
        foreach (['>Dashboard<', 'Roles and Permissions', 'Master Data', 'Fleet Transaction', 'WhatsApp Attendance', route('vehicles.index'), route('drivers.index')] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html, "Sidebar shows {$hidden}");
        }
    }

    public function test_other_modules_are_blocked(): void
    {
        $this->actingAs($this->sm);
        foreach (['/dashboard', '/admin/dashboard', '/vehicles', '/drivers', '/drivers/create', '/dailyMileages', '/whatsapp-attendance', '/users'] as $url) {
            $this->get($url)->assertRedirect(route('driverAttendances.index'));
        }
        $this->post('/whatsapp-attendance/confirm', [])->assertForbidden();
        $this->post('/logout')->assertRedirect(route('login'));
    }

    public function test_admin_is_unaffected(): void
    {
        $this->actingAs($this->admin);
        $html = $this->get('/driverAttendances')->assertOk()->getContent();
        $this->assertStringContainsString('Dashboard', $html);
        $this->get('/dashboard')->assertOk();
    }

    public function test_app_login_and_attendance_api(): void
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'stationmaster@fms.com', 'password' => 'Station@123', 'device_name' => 'test',
        ])->assertOk()->json();
        $this->assertTrue($login['permissions']['driver_attendances']);
        $this->assertTrue($login['permissions']['vehicle_attendances']);

        $this->app['auth']->forgetGuards();
        $h = ['Authorization' => 'Bearer ' . $login['token'], 'Accept' => 'application/json'];
        $this->getJson('/api/v1/driver-attendances', $h)->assertOk();
        $form = $this->getJson('/api/v1/vehicle-attendances/form-data', $h)->assertOk()->json();
        $this->assertNotEmpty($form);
    }
}
