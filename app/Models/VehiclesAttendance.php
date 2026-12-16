<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VehiclesAttendance extends Model
{
    /** A Station Master only sees their own stations (see App\Support\StationAccess). */
    protected static function booted(): void
    {
        static::addGlobalScope('station_access', fn ($query) => \App\Support\StationAccess::scopeVehicleAttendances($query));
    }

    protected $fillable = [
        'vehicle_id',
        'date',
        'status',
        'pool_id',
    ];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function attendanceStatus()
    {
        return $this->belongsTo(AttendanceStatus::class, 'status');
    }
    public function pool()
    {
        return $this->belongsTo(Vehicle::class, 'pool_id');
    }
}
