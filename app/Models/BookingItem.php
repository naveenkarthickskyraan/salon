<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One service of a booking, done by one staff member. Name, duration and price are snapshots. */
class BookingItem extends Model
{
    protected $fillable = [
        'booking_id', 'salon_service_id', 'salon_staff_id',
        'service_name', 'for_whom', 'duration_minutes', 'price', 'discount',
        'starts_at', 'ends_at', 'rating',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at'   => 'datetime',
        'price'     => 'decimal:2',
        'discount'  => 'decimal:2',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(SalonStaff::class, 'salon_staff_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(SalonService::class, 'salon_service_id');
    }
}