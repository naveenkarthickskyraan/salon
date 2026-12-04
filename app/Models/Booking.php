<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_ONLINE = 'online';

    public const STATUS_PENDING   = 'pending';   // online booking waiting for the salon to accept ("New" tab)
    public const STATUS_CONFIRMED = 'confirmed'; // accepted, or manual booking ("Upcoming" tab)
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'salon_id', 'customer_id', 'source', 'status',
        'booking_date', 'starts_at', 'ends_at',
        'subtotal', 'discount', 'salon_discount_percent', 'salon_discount', 'tax', 'total',
        'created_by',
        'accepted_at', 'completed_at',
        'payment_method', 'paid_at',
        'cancelled_by', 'cancel_reason', 'cancelled_at',
        'review', 'rated_at',
    ];

    protected $casts = [
        'booking_date' => 'date',
        'starts_at'    => 'datetime',
        'ends_at'      => 'datetime',
        'accepted_at'  => 'datetime',
        'completed_at' => 'datetime',
        'paid_at'      => 'datetime',
        'cancelled_at' => 'datetime',
        'rated_at'     => 'datetime',
        'subtotal'     => 'decimal:2',
        'discount'     => 'decimal:2',
        'salon_discount_percent' => 'decimal:2',
        'salon_discount'         => 'decimal:2',
        'tax'          => 'decimal:2',
        'total'        => 'decimal:2',
    ];

    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BookingItem::class)->orderBy('starts_at');
    }
}