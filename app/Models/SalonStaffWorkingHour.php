<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalonStaffWorkingHour extends Model
{
    protected $fillable = ['salon_staff_id', 'day', 'is_open', 'opening_time', 'closing_time'];

    protected $casts = ['is_open' => 'boolean'];

    public function staff()
    {
        return $this->belongsTo(SalonStaff::class, 'salon_staff_id');
    }
}