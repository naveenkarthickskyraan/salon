<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Model
{
    use HasApiTokens;

    protected $fillable = [
        'name', 'country_code', 'mobile', 'mobile_verified_at',
        'email', 'gender', 'birthday', 'photo',
        'otp', 'otp_expires_at', 'otp_attempts',
        'device_id', 'device_token', 'device_type', 'app_version',
        'is_active',
    ];

    protected $hidden = ['otp'];

    protected $casts = [
        'mobile_verified_at' => 'datetime',
        'otp_expires_at'     => 'datetime',
        'birthday'           => 'date',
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