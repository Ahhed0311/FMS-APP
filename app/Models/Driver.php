<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Driver extends Model
{
    /** A Station Master only sees their own stations (see App\Support\StationAccess). */
    protected static function booted(): void
    {
        static::addGlobalScope('station_access', fn ($query) => \App\Support\StationAccess::scopeDrivers($query));
    }

    use HasFactory;

    protected $casts = [
        'dob' => 'date',
        'employment_date' => 'date',
        'cnic_expiry_date' => 'date',
        'eobi_start_date' => 'date',
        'license_expiry_date' => 'date',
        'uniform_issue_date' => 'date',
        'sandal_issue_date' => 'date',
        'last_date' => 'date',
        'is_available' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected $fillable = [
        'serial_no',
        'full_name',
        'father_name',
        'mother_name',
        'phone',
        'salary',
        'account_no',
        'driver_status_id',
        'driver_type',
        'marital_status_id',
        'dob',
        'vehicle_id',
        'station_id',
        'shift_timing_id',
        'is_available',
        'cnic_no',
        'cnic_expiry_date',
        'cnic_file',
        'eobi_no',
        'eobi_start_date',
        'eobi_card_file',
        'picture_file',
        'medical_report_file',
        'authority_letter_file',
        'employment_date',
        'employee_card_file',
        'ddc_file',
        'third_party_driver_file',
        'license_no',
        'license_category_id',
        'license_expiry_date',
        'license_file',
        'uniform_issue_date',
        'sandal_issue_date',
        'address',
        'last_date',
        'employee_code',      // new
        'ke_card_serial',     // new
        'location',           // new
        'designation',        // new
    ];

    protected $attributes = [
        'driver_type' => 'regular',
    ];


    public function driverStatus()
    {
        return $this->belongsTo(DriverStatus::class, 'driver_status_id');
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function station()
    {
        return $this->belongsTo(Station::class, 'station_id');
    }

    public function primaryVehicles()
    {
        return $this->hasMany(Vehicle::class, 'primary_driver_id');
    }

    public function currentVehicles()
    {
        return $this->hasMany(Vehicle::class, 'current_driver_id');
    }

    public function poolVehicles()
    {
        return $this->belongsToMany(Vehicle::class, 'vehicle_pool_drivers')
            ->withTimestamps();
    }

    public function maritalStatus()
    {
        return $this->belongsTo(MaritalStatus::class, 'marital_status_id');
    }

    public function licenseCategory()
    {
        return $this->belongsTo(LicenseCategory::class, 'license_category_id');
    }

    public function shiftTiming()
    {
        return $this->belongsTo(ShiftTimings::class, 'shift_timing_id');
    }


    public function salaries()
    {
        return $this->hasMany(Salary::class);
    }

    public function advance()
    {
        return $this->hasOne(EmployeeAdvance::class)
            ->where('is_closed', false)
            ->latest('advance_date'); // get the latest open advance
    }


    public static function GetSerialNumber()
    {
        $serial_no = DB::table('drivers');
        $serial_no = $serial_no->select(DB::RAW("LPAD(IFNULL( MAX( id ) +1, 1 ),9,'0') AS id"));
        $serial_no = $serial_no->first()->id;

        return $serial_no;
    }

    public function getAdvanceBalanceAttribute()
    {
        return $this->advance()
            ->where('is_closed', false)
            ->sum('remaining_amount');
    }

    public function attendances()
    {
        return $this->hasMany(DriversAttendance::class, 'driver_id');
    }

    /**
     * Operating station name for the driver.
     *
     * Regular drivers are stationed through their assigned vehicle, while pool
     * drivers carry a station of their own, so fall back between the two. Used
     * by the attendance table and the attendance exports.
     */
    public function getStationNameAttribute(): string
    {
        return $this->vehicle?->station?->area
            ?: ($this->station?->area ?: 'N/A');
    }

    public function scopeRegular($query)
    {
        return $query->where('driver_type', 'regular');
    }

    public function scopePool($query)
    {
        return $query->where('driver_type', 'pool');
    }
}
