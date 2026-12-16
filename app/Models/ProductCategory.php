<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;


class ProductCategory extends Model
{
    protected $table = 'product_category';
    protected $fillable = ['name'];

    public static function GetSerialNumber()
    {
        $serial_no = DB::table('product_category');
        $serial_no = $serial_no->select(DB::RAW("LPAD(IFNULL( MAX( id ) +1, 1 ),9,'0') AS id"));
        $serial_no = $serial_no->first()->id;

        return $serial_no;
    }
}
