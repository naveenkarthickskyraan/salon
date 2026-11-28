<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalonStaffRole extends Model
{
    protected $table = 'salon_staff_roles';

    protected $fillable = [
        'salon_id',
        'name',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function staff()
    {
        return $this->hasMany(SalonStaff::class, 'role_id');
    }
}