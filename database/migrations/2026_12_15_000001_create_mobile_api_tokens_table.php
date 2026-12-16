<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign-in tokens for the FMS mobile app.
 *
 * The portal itself signs in with a session cookie, which a phone app cannot
 * use. Each row is one signed-in phone: the app sends the token in an
 * "Authorization: Bearer ..." header and the API looks it up here. Only a
 * SHA-256 hash of the token is stored, so a copy of this table cannot be used
 * to sign in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_api_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('name', 120)->nullable();
            $table->char('token', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_api_tokens');
    }
};
