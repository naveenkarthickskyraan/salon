<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffInactiveReason extends Model
{
    protected $fillable = ['name', 'requires_dates', 'sort_order', 'is_active'];

    protected $casts = [
        'requires_dates' => 'boolean',
        'is_active'      => 'boolean',
    ];
}