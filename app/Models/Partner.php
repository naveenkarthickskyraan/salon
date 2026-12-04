<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Partner extends Authenticatable
{
    use HasApiTokens;

    public const ROLE_OWNER   = 'owner';
    public const ROLE_MANAGER = 'manager';


    protected $fillable = [
        'email', 'role', 'managed_salon_id', 'password', 'otp', 'otp_expires_at', 'email_verified_at',
        'google_id', 'apple_id', 'device_id', 'device_token', 'device_type', 'app_version',
        'owner_id', 'name', 'gender', 'mobile_number', 'mobile_verified_at', 'profile_image', 'is_active',
    ];

    protected $hidden = ['password', 'otp'];
   protected $casts = [
        'password' => 'hashed',
        'otp_expires_at' => 'datetime',
        'email_verified_at' => 'datetime',
        'mobile_verified_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function isManager(): bool
    {
        return $this->role === self::ROLE_MANAGER;
    }


    public function salon() { 
        return $this->hasOne(\App\Models\Salon::class); 
    }

    public function managedSalon()
    {
        return $this->belongsTo(\App\Models\Salon::class, 'managed_salon_id');
    }

    public function managers()
    {
        return $this->hasMany(Partner::class, 'owner_id')->where('role', self::ROLE_MANAGER);
    }
}