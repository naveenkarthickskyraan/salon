<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Offer extends Model
{
    public const TYPE_DISCOUNT = 'discount'; // percentage off each service
    public const TYPE_FLAT     = 'flat';     // flat amount off each service

    public const APPLY_ALL      = 'all';
    public const APPLY_CATEGORY = 'category';
    public const APPLY_SERVICE  = 'service';

    protected $fillable = [
        'salon_id', 'name', 'type', 'value',
        'starts_on', 'ends_on',
        'apply_to', 'target_ids',
        'is_active',
    ];

    protected $casts = [
        'value'      => 'decimal:2',
        'starts_on'  => 'date',
        'ends_on'    => 'date',
        'target_ids' => 'array',
        'is_active'  => 'boolean',
    ];

    /** active | upcoming | inactive | expired */
    public function status(): string
    {
        $today = today();

        if ($this->ends_on->lt($today)) {
            return 'expired';
        }
        if (!$this->is_active) {
            return 'inactive';
        }
        if ($this->starts_on->gt($today)) {
            return 'upcoming';
        }

        return 'active';
    }

    private function number(): string
    {
        return rtrim(rtrim(number_format((float) $this->value, 2, '.', ''), '0'), '.');
    }

    /** "10% Discount" / "Flat ₹200" (offer list) */
    public function label(): string
    {
        return $this->type === self::TYPE_DISCOUNT
            ? $this->number() . '% Discount'
            : 'Flat ₹' . $this->number();
    }

    /** "5% Dic" / "Flat ₹70" (shown on a booking item) */
    public function shortLabel(): string
    {
        return $this->type === self::TYPE_DISCOUNT
            ? $this->number() . '% Dic'
            : 'Flat ₹' . $this->number();
    }

    public function appliesTo(SalonService $service): bool
    {
        $ids = array_map('intval', $this->target_ids ?? []);

        return match ($this->apply_to) {
            self::APPLY_ALL      => true,
            self::APPLY_CATEGORY => in_array((int) $service->salon_category_id, $ids, true),
            self::APPLY_SERVICE  => in_array((int) $service->id, $ids, true),
            default              => false,
        };
    }

    /** Amount taken off one service that costs $price (never more than the price). */
    public function discountFor(float $price): float
    {
        $amount = $this->type === self::TYPE_DISCOUNT
            ? $price * (float) $this->value / 100
            : (float) $this->value;

        return round(min($amount, $price), 2);
    }
}