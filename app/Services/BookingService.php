<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Offer;
use App\Models\Salon;
use App\Models\SalonService;
use App\Models\SalonStaff;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Availability + pricing engine (shared by manual booking now, customer booking later).
 *
 * Rules:
 *  - Services of one booking run back to back, starting at the chosen time, in the order sent.
 *  - Each service has its own professional.
 *  - A professional is free when: active, performs the service, the whole service window is inside
 *    their working hours, and no other (non cancelled) booking item overlaps that window.
 */
class BookingService
{
    private const REASONS = [
        'inactive'    => 'This professional is inactive.',
        'not_working' => 'This professional is not working at this time.',
        'booked'      => 'This professional is already booked at this time.',
    ];

    public function slotMinutes(): int
    {
        return max(5, (int) config('booking.slot_minutes', 30));
    }

    public function taxPercent(): float
    {
        return (float) config('booking.tax_percent', 0);
    }

    public function url(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }

    /** [open, close] on that date from a working-hours collection, or null when closed. */
    public function window(Collection $hours, Carbon $date): ?array
    {
        $row = $hours->first(fn ($h) => strtolower($h->day) === strtolower($date->englishDayOfWeek));

        if (!$row || !$row->is_open || !$row->opening_time || !$row->closing_time) {
            return null;
        }

        $open  = Carbon::parse($date->toDateString() . ' ' . $row->opening_time);
        $close = Carbon::parse($date->toDateString() . ' ' . $row->closing_time);

        return $close->gt($open) ? [$open, $close] : null;
    }

    /** staff_id => [[start, end], ...] of non cancelled booking items on that date. */
    public function busy(array $staffIds, Carbon $date, ?int $ignoreBookingId = null): array
    {
        if (!$staffIds) {
            return [];
        }

        return BookingItem::whereIn('salon_staff_id', $staffIds)
            ->whereHas('booking', function ($q) use ($date, $ignoreBookingId) {
                $q->whereDate('booking_date', $date->toDateString())
                  ->where('status', '!=', 'cancelled');

                if ($ignoreBookingId) {
                    $q->where('id', '!=', $ignoreBookingId);
                }
            })
            ->get(['salon_staff_id', 'starts_at', 'ends_at'])
            ->groupBy('salon_staff_id')
            ->map(fn ($g) => $g->map(fn ($i) => [$i->starts_at, $i->ends_at])->all())
            ->all();
    }

    /** null = available, otherwise inactive | not_working | booked. */
    public function staffReason(SalonStaff $staff, Carbon $date, Carbon $s, Carbon $e, array $busy): ?string
    {
        if (!$staff->is_active) {
            return 'inactive';
        }

        $w = $this->window($staff->workingHours, $date);

        if (!$w || $s->lt($w[0]) || $e->gt($w[1])) {
            return 'not_working';
        }

        foreach ($busy[$staff->id] ?? [] as [$bs, $be]) {
            if ($bs->lt($e) && $be->gt($s)) {
                return 'booked';
            }
        }

        return null;
    }

    /** Step 2 of the app: time slots of a day. A slot is available when at least one professional is free. */
    public function slots(Salon $salon, Carbon $date): array
    {
        $win = $this->window($salon->workingHours, $date);

        if (!$win) {
            return ['closed' => true, 'slots' => []];
        }

        $staff = SalonStaff::where('salon_id', $salon->id)->where('is_active', true)->with('workingHours')->get();
        $busy  = $this->busy($staff->pluck('id')->all(), $date);
        $step  = $this->slotMinutes();
        $slots = [];

        for ($t = $win[0]->copy(); $t->copy()->addMinutes($step)->lte($win[1]); $t->addMinutes($step)) {
            $s = $t->copy();
            $e = $s->copy()->addMinutes($step);

            $available = $s->gt(now())
                && $staff->contains(fn ($st) => $this->staffReason($st, $date, $s, $e, $busy) === null);

            $slots[] = ['time' => $s->format('H:i'), 'label' => $s->format('g:i A'), 'available' => $available];
        }

        return ['closed' => false, 'slots' => $slots];
    }

    /** serviceId => [start, end], services back to back. */
    public function schedule(Carbon $start, Collection $services): array
    {
        $cursor = $start->copy();
        $out    = [];

        foreach ($services as $svc) {
            $s = $cursor->copy();
            $e = $s->copy()->addMinutes((int) $svc->duration_minutes);

            $out[$svc->id] = [$s, $e];
            $cursor = $e;
        }

        return $out;
    }

    /** Step 4 of the app: professionals per selected service, with availability. */
    public function staffOptions(Salon $salon, Carbon $start, Collection $services): array
    {
        $date  = $start->copy()->startOfDay();
        $staff = SalonStaff::where('salon_id', $salon->id)->with(['workingHours', 'services', 'staffRole'])->get();
        $busy  = $this->busy($staff->pluck('id')->all(), $date);
        $sched = $this->schedule($start, $services);
        $out   = [];

        foreach ($services as $svc) {
            [$s, $e] = $sched[$svc->id];

            $list = $staff
                ->filter(fn ($st) => $st->services->contains('id', $svc->id))
                ->map(function ($st) use ($date, $s, $e, $busy) {
                    $reason = $this->staffReason($st, $date, $s, $e, $busy);

                    return [
                        'id'        => $st->id,
                        'name'      => $st->name,
                        'role'      => $st->staffRole?->name,
                        'photo'     => $this->url($st->photo),
                        'status'    => $st->is_active ? 'active' : 'inactive',
                        'available' => $reason === null,
                        'reason'    => $reason ? self::REASONS[$reason] : null,
                    ];
                })
                ->sortByDesc('available')
                ->values();

            $out[] = [
                'service_id'    => $svc->id,
                'service_name'  => $svc->name,
                'start_time'    => $s->format('H:i'),
                'end_time'      => $e->format('H:i'),
                'professionals' => $list,
            ];
        }

        return $out;
    }

    /**
     * Validates a booking and prices it. Throws ValidationException when anything does not fit.
     * $selection = [['service_id' => 1, 'staff_id' => 3], ...] in the order they are done.
     * Pass $lock = true inside a DB transaction when you are about to save (locks the staff rows).
     */
    public function plan(Salon $salon, Carbon $start, array $selection, ?int $ignoreBookingId = null, bool $lock = false): array
    {
        $date   = $start->copy()->startOfDay();
        $errors = [];

        if ($start->lte(now())) {
            throw ValidationException::withMessages(['time' => ['Please select a future time.']]);
        }

        $services = SalonService::where('salon_id', $salon->id)
            ->where('is_active', true)
            ->whereIn('id', array_column($selection, 'service_id'))
            ->get()
            ->keyBy('id');

        foreach ($selection as $i => $row) {
            if (!$services->has($row['service_id'])) {
                $errors["services.$i.service_id"] = ['This service is not available at this salon.'];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $staffQuery = SalonStaff::where('salon_id', $salon->id)
            ->whereIn('id', array_column($selection, 'staff_id'))
            ->with(['workingHours', 'services']);

        if ($lock) {
            $staffQuery->lockForUpdate();
        }

        $staff  = $staffQuery->get()->keyBy('id');
        $busy   = $this->busy($staff->keys()->all(), $date, $ignoreBookingId);
        $window = $this->window($salon->workingHours, $date);
        $cursor = $start->copy();
        $items  = [];
        $offers = $this->activeOffers($salon, $date);

        foreach ($selection as $i => $row) {
            $svc = $services[$row['service_id']];
            $st  = $staff->get($row['staff_id']);
            $s   = $cursor->copy();
            $e   = $s->copy()->addMinutes((int) $svc->duration_minutes);

            $cursor = $e;

            if (!$window || $s->lt($window[0]) || $e->gt($window[1])) {
                $errors['time'] = ['Selected time is outside the salon working hours.'];
            }

            if (!$st) {
                $errors["services.$i.staff_id"] = ['Selected professional does not belong to this salon.'];
                continue;
            }

            if (!$st->services->contains('id', $svc->id)) {
                $errors["services.$i.staff_id"] = ["{$st->name} does not perform {$svc->name}."];
                continue;
            }

            if ($reason = $this->staffReason($st, $date, $s, $e, $busy)) {
                $errors["services.$i.staff_id"] = [self::REASONS[$reason]];
                continue;
            }

            $offer = $this->bestOffer($offers, $svc, (float) $svc->price);

            $items[] = [
                'salon_service_id' => $svc->id,
                'salon_staff_id'   => $st->id,
                'requested_staff_id' => $st->id, // "Selected By Customer" in the change professional screen
                'service_name'     => $svc->name,
                'for_whom'         => $svc->for_whom,
                'duration_minutes' => (int) $svc->duration_minutes,
                'price'            => (float) $svc->price,
                'discount'         => $offer['discount'],
                'offer_id'         => $offer['offer_id'],
                'offer_label'      => $offer['offer_label'],
                'starts_at'        => $s,
                'ends_at'          => $e,
                'staff'            => ['id' => $st->id, 'name' => $st->name, 'photo' => $this->url($st->photo)],
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $t = $this->totals(
            array_sum(array_column($items, 'price')),
            array_sum(array_column($items, 'discount'))
        );

        return [
            'starts_at' => $start,
            'ends_at'   => $cursor,
            'items'     => $items,
            'subtotal'  => $t['subtotal'],
            'discount'  => $t['discount'],
            'tax'       => $t['tax'],
            'total'     => $t['total'],
        ];
    }

    public function reasonText(string $reason): string
    {
        return self::REASONS[$reason] ?? 'This professional is not available.';
    }

    /** Offers of the salon that are switched on and valid on that date. */
    public function activeOffers(Salon $salon, Carbon $date): Collection
    {
        return Offer::where('salon_id', $salon->id)
            ->where('is_active', true)
            ->whereDate('starts_on', '<=', $date->toDateString())
            ->whereDate('ends_on', '>=', $date->toDateString())
            ->get();
    }

    /** The best (largest) discount among the offers that apply to this service. */
    public function bestOffer(Collection $offers, SalonService $service, float $price): array
    {
        $best = ['offer_id' => null, 'offer_label' => null, 'discount' => 0.0];

        foreach ($offers as $offer) {
            if (!$offer->appliesTo($service)) {
                continue;
            }

            $amount = $offer->discountFor($price);

            if ($amount > $best['discount']) {
                $best = ['offer_id' => $offer->id, 'offer_label' => $offer->shortLabel(), 'discount' => $amount];
            }
        }

        return $best;
    }

    /**
     * subtotal  = sum of the service prices (before any discount)
     * discount  = offer discounts
     * salon discount (percent entered at checkout) is taken from (subtotal - discount)
     * tax       = on what is left
     */
    public function totals(float $subtotal, float $offerDiscount, float $salonPercent = 0.0): array
    {
        $base  = max(0, $subtotal - $offerDiscount);
        $salon = $salonPercent > 0 ? round($base * $salonPercent / 100, 2) : 0.0;
        $tax   = round(max(0, $base - $salon) * $this->taxPercent() / 100, 2);

        return [
            'subtotal'            => round($subtotal, 2),
            'discount'            => round($offerDiscount, 2),
            'salon_discount_base' => round($base, 2),
            'salon_discount'      => $salon,
            'tax'                 => $tax,
            'total'               => round($base - $salon + $tax, 2),
        ];
    }

    /** Recalculates money and the time range of a booking after items or the salon discount changed. */
    public function recalculate(Booking $booking): Booking
    {
        $items = $booking->items()->get();

        $t = $this->totals(
            (float) $items->sum('price'),
            (float) $items->sum('discount'),
            (float) $booking->salon_discount_percent
        );

        $booking->update([
            'subtotal'       => $t['subtotal'],
            'discount'       => $t['discount'],
            'salon_discount' => $t['salon_discount'],
            'tax'            => $t['tax'],
            'total'          => $t['total'],
            'starts_at'      => $items->min('starts_at'),
            'ends_at'        => $items->max('ends_at'),
        ]);

        return $booking;
    }
}