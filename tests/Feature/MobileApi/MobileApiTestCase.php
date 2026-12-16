<?php

namespace Tests\Feature\MobileApi;

use App\Models\MobileApiToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Base for the mobile API tests.
 *
 * These tests check that the API does exactly what the portal screens do, so
 * they run the same action both ways - once through the portal's own
 * controller, once through the API - and compare what ends up in the
 * database. That needs the real attendance tables, which the project's
 * migrations cannot build, so they run against a COPY of the portal database
 * and skip themselves anywhere else. Every test is rolled back.
 *
 * To run them, import a copy of the database into MySQL/MariaDB, run the
 * mobile_api_tokens migration on it, then:
 *
 *   DB_CONNECTION=mysql DB_DATABASE=fms_copy DB_USERNAME=... DB_PASSWORD=... \
 *     php artisan test tests/Feature/MobileApi
 *
 * Never point them at the live database.
 */
abstract class MobileApiTestCase extends TestCase
{
    use DatabaseTransactions;

    protected User $admin;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql'
            || ! Schema::hasTable('drivers_attendances')
            || ! Schema::hasTable('mobile_api_tokens')) {
            $this->markTestSkipped('Needs a MySQL copy of the portal database with the mobile_api_tokens migration run.');
        }

        // A user of the portal's Admin role, which holds both permissions.
        $this->admin = User::where('role_id', 1)->where('is_active', 1)->firstOrFail();
        $this->actingAs($this->admin);

        [, $this->token] = MobileApiToken::issue($this->admin, 'tests');
    }

    protected function api(string $method, string $uri, array $data = [])
    {
        // The portal session from actingAs() must not leak into API calls.
        $this->app['auth']->forgetGuards();

        $response = $this->withHeaders([
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $this->token,
        ])->json($method, '/api/v1/' . ltrim($uri, '/'), $data);

        $this->actingAs($this->admin);

        return $response;
    }

    /**
     * Runs $action inside a savepoint, captures $snapshot() and undoes it, so
     * the same action can then be repeated the other way.
     */
    protected function tryAndUndo(callable $action, callable $snapshot): array
    {
        DB::beginTransaction();

        try {
            $action();

            return $snapshot();
        } finally {
            DB::rollBack();
        }
    }

    /** A past date on which none of $ids has any active attendance in $table. */
    protected function freeDate(string $table, string $column, array $ids): string
    {
        for ($daysBack = 1; $daysBack <= 400; $daysBack++) {
            $date = now()->subDays($daysBack)->toDateString();

            $taken = DB::table($table)
                ->where('is_active', 1)
                ->where('date', $date)
                ->whereIn($column, $ids)
                ->exists();

            if (! $taken) {
                return $date;
            }
        }

        $this->fail('No free date found for the test.');
    }
}
