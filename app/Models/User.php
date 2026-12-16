<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /**
     * The table associated with the model.
     * If you're using `ec_customers`, uncomment the line below:
     */
    // protected $table = 'ec_customers';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<string>
     */
    protected $fillable = [
        'name',
        'email',
        'designation_id',
        'role_id',
        'phone',
        'password',
        'address',
        'license_no',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be type cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    /**
     * Relationships to country and city (optional)
     */

    public function designation()
    {
        return $this->belongsTo(Designation::class);
    }

    public static function GetSerialNumber()
    {
        $serial_no = DB::table('users');
        $serial_no = $serial_no->select(DB::RAW("LPAD(IFNULL( MAX( id ) +1, 1 ),9,'0') AS id"));
        $serial_no = $serial_no->first()->id;

        return $serial_no;
    }


    public function role()
    {
        return $this->belongsTo(Role::class);
    }


    public function isAdmin(): bool
    {
        return $this->role && $this->role->slug === 'admin';
    }

    /** Station Masters may only use the Attendance module (see StationMasterOnly). */
    public function isStationMaster(): bool
    {
        return $this->role && $this->role->slug === 'station-master';
    }

    /** Stations a Station Master looks after (user_stations). */
    public function stations()
    {
        return $this->belongsToMany(Station::class, 'user_stations')->withTimestamps();
    }

    /** @var array<int>|null */
    private ?array $assignedStationIdsCache = null;

    /**
     * Ids of the stations assigned to this user, read once per request.
     * Read straight from user_stations so no station scope is involved.
     *
     * @return array<int>
     */
    public function assignedStationIds(): array
    {
        return $this->assignedStationIdsCache ??= DB::table('user_stations')
            ->where('user_id', $this->getKey())
            ->pluck('station_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Forget the cached station ids (after they are changed). */
    public function forgetAssignedStationIds(): void
    {
        $this->assignedStationIdsCache = null;
    }

    public function hasRole($roles): bool
    {
        if (is_array($roles)) {
            return in_array($this->role->slug, $roles);
        }
        return $this->role->slug === $roles;
    }

    public function warehouse()
    {
        // Assumes each user has ONE warehouse assigned, foreign key in warehouses table: user_id
        return $this->hasOne(\App\Models\Warehouse::class, 'manager_id', 'id');
    }
    public function hasPermission(string $permissionLabel): bool
    {
        if (!$this->role) {
            return false;
        }

        return $this->role
            ->permissions
            ->contains('label', $permissionLabel);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'created_by');
    }
}
