<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A salon location. The first salon of a partner is the main branch (is_main = true),
 * later ones are sub branches that point to the main one through parent_salon_id.
 */
class Salon extends Model
{
    protected $fillable = [
        'partner_id', 'is_main', 'parent_salon_id',
        'business_name', 'business_type',
        'email', 'email_verified_at',
        'owner_name',
        'mobile_number', 'mobile_verified_at',
        'alternative_number', 'alternative_number_verified_at',
        'pincode', 'country', 'state', 'city', 'locality',
        'address_line', 'landmark', 'latitude', 'longitude',
    ];

    protected $casts = [
        'is_main'                        => 'boolean',
        'email_verified_at'              => 'datetime',
        'mobile_verified_at'             => 'datetime',
        'alternative_number_verified_at' => 'datetime',
        'latitude'                       => 'float',
        'longitude'                      => 'float',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** Cover images (used by SalonSetupController). Uses your existing SalonImage model. */
    public function coverImages(): HasMany
    {
        return $this->hasMany(SalonCoverImage::class)->orderBy('sort_order');
    }

    /** Kept so existing code that calls ->images() keeps working. */
    public function images(): HasMany
    {
        return $this->coverImages();
    }

    public function workingHours(): HasMany
    {
        return $this->hasMany(SalonWorkingHour::class);
    }
    public function categories(): HasMany
    {
        return $this->hasMany(SalonCategory::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(SalonService::class);
    }
    public function staff()
    {
        return $this->hasMany(SalonStaff::class);
    }
    public function customers()
    {
        return $this->belongsToMany(Customer::class, 'customer_salon')
            ->withPivot(['source', 'is_active'])
            ->withTimestamps();
    }
}