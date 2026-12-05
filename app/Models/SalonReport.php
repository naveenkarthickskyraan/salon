<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalonReport extends Model
{
    public const REASONS = [
        'service_not_provided' => 'Salon did not provide the service',
        'professional_arrived_late' => 'Professional arrived late',
        'wrong_service_provided' => 'Wrong service provided',
        'misbehavior' => 'Misbehavior',
        'unprofessional_behaviour' => 'Unprofessional behaviour',
        'cleanliness_issue' => 'Cleanliness issue',
        'booking_marked_completed_without_service' => 'Booking marked completed without service',
        'other' => 'Other',
    ];

    protected $fillable = ['salon_id', 'customer_id', 'reason', 'details', 'status'];

    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
