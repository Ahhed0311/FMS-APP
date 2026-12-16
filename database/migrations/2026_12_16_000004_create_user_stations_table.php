<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stations assigned to a user. Used for the Station Master role: a Station
 * Master only sees and marks attendance for the vehicles and drivers of the
 * stations listed here (see App\Support\StationAccess).
 *
 * stations is a MyISAM table, so station_id is indexed but cannot carry a
 * foreign key; user_id does.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_stations')) {
            return;
        }

        Schema::create('user_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->integer('station_id')->index();
            $table->timestamps();

            $table->unique(['user_id', 'station_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_stations');
    }
};
