<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalonStaffLeave extends Model
{
    protected $table = 'salon_staff_leaves';

    protected $fillable = [
        'salon_staff_id',
        'reason_id',
        'other_reason',
        'start_date',
        'end_date',
        'status',
    ];

    public function staff()
    {
        return $this->belongsTo(SalonStaff::class, 'salon_staff_id');
    }

    public function reason()
    {
        return $this->belongsTo(
            StaffInactiveReason::class,
            'reason_id'
        );
    }
}