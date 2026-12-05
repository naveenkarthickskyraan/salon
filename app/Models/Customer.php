<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = [
        'name', 'country_code', 'mobile', 'mobile_verified_at',
        'email', 'gender', 'birthday', 'photo', 'mobile_changed_at', 'looking_for',
        'otp', 'otp_expires_at', 'otp_attempts',
        'device_id', 'device_token', 'device_type', 'app_version',
        'is_active',
    ];

    protected $hidden = ['otp'];

    protected $casts = [
        'mobile_verified_at' => 'datetime',
        'mobile_changed_at'  => 'datetime',
        'otp_expires_at'     => 'datetime',
        'birthday'           => 'date',
        'looking_for'        => 'array',
        'is_active'          => 'boolean',
    ];

    public function toApiArray(): array
    {
        return [
            'id'        => $this->id,
            'name'      => $this->name,
            'mobile'    => [
                'country_code' => $this->country_code,
                'number'       => $this->mobile,
                'full'         => $this->country_code . ' ' . $this->mobile,
            ],
            'email'     => $this->email,
            'gender'    => $this->gender,
            'looking_for' => $this->looking_for ?? [],
            'birthday'  => $this->birthday?->format('Y-m-d'),
            'photo_url' => $this->photo ? Storage::disk('public')->url($this->photo) : null,
        ];
    }
    public function salons()
    {
        return $this->belongsToMany(Salon::class, 'customer_salon')
            ->withPivot(['source', 'is_active'])
            ->withTimestamps();
    }
}
