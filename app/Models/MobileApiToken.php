<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One signed-in phone of the FMS mobile app. See the migration
 * create_mobile_api_tokens_table for why only a hash is kept.
 */
class MobileApiToken extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'token',
        'last_used_at',
        'expires_at',
    ];

    protected $hidden = ['token'];

    protected $casts = [
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Creates a token for the user and returns the plain text, which is shown
     * to the app once and never stored.
     */
    public static function issue(User $user, ?string $deviceName = null): array
    {
        $plain = Str::random(64);
        $days = (int) config('mobile_api.token_lifetime_days', 60);

        $token = static::create([
            'user_id' => $user->id,
            'name' => $deviceName ? Str::limit($deviceName, 115, '') : null,
            'token' => hash('sha256', $plain),
            'expires_at' => $days > 0 ? now()->addDays($days) : null,
        ]);

        return [$token, $plain];
    }

    public static function findByPlainText(string $plain): ?self
    {
        return static::where('token', hash('sha256', $plain))->first();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
