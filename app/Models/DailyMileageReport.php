<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DailyMileageReport extends Model
{
    protected $table = 'daily_mileage_report';

    protected $fillable = [
        'vehicle_id',
        'report_date',
        'mileage',
        'previous_km',
    	'current_km',
    ];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function mileageStatus()
    {
        return $this->belongsTo(MileageStatus::class, 'mileage');
    }


    public static function GetSerialNumber()
    {
        $serial_no = DB::table('daily_mileage_report');
        $serial_no = $serial_no->select(DB::RAW("LPAD(IFNULL( MAX( id ) +1, 1 ),9,'0') AS id"));
        $serial_no = $serial_no->first()->id;

        return $serial_no;
    }
}
