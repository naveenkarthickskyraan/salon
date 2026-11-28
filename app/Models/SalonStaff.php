<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class SalonStaff extends Model
{
    protected $table = 'salon_staff';

    public const DAYS = [
        'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
    ];

    protected $fillable = [
        'salon_id',
        'name',
        'role_id',
        'other_role',
        'gender',
        'phone',
        'email',
        'photo',
        'is_active',
        'inactive_reason_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    // Staff role (master table)
    public function staffRole()
    {
        return $this->belongsTo(SalonStaffRole::class, 'role_id');
    }

    // Why the staff is inactive (master table)
    public function inactiveReason()
    {
        return $this->belongsTo(StaffInactiveReason::class, 'inactive_reason_id');
    }

    public function services()
    {
        return $this->belongsToMany(
            SalonService::class,
            'salon_staff_service',
            'salon_staff_id',
            'salon_service_id'
        )->withTimestamps();
    }

    public function workingHours()
    {
        return $this->hasMany(SalonStaffWorkingHour::class);
    }

    public function leaves()
    {
        return $this->hasMany(
            SalonStaffLeave::class,
            'salon_staff_id'
        );
    }

    public function latestLeave()
    {
    return $this->hasOne(
            SalonStaffLeave::class,
            'salon_staff_id'
        )->latestOfMany();
    }

    /** Customer side should list only these. */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Wire this to your bookings table. With dates, check only that leave period. */
    public function hasUpcomingBookings(?string $from = null, ?string $to = null): bool
    {
        return false;
    }

    public static function formatHours($hours): array
    {
        return collect($hours)
            ->sortBy(fn ($h) => array_search($h->day, self::DAYS))
            ->map(fn ($h) => [
                'day'          => $h->day,
                'is_open'      => (int) $h->is_open,
                'opening_time' => $h->opening_time ? substr($h->opening_time, 0, 5) : "",
                'closing_time' => $h->closing_time ? substr($h->closing_time, 0, 5) : "",
            ])
            ->values()
            ->all();
    }

    public function toApiArray(bool $detail = false): array
    {
        $latestLeave = $this->latestLeave;
        $inactiveReason = $this->inactiveReason;

        $row = [
            'id'         => $this->id,
            'name'       => $this->name,
            'role_id'    => $this->role_id,
            'role'       => $this->other_role ?: $this->staffRole?->name,
            'other_role' => $this->other_role ?? '',
            'photo_url'  => $this->photo
                ? Storage::disk('public')->url($this->photo)
                : '',
            'is_active'  => (bool) $this->is_active,

            'inactive' => [
                'reason_id' => $inactiveReason?->id ?? '',
                'reason' => $inactiveReason?->name ?? '',
                'leave_start_date' => $latestLeave?->start_date
                    ? \Carbon\Carbon::parse($latestLeave->start_date)->format('Y-m-d')
                    : '',
                'leave_end_date' => $latestLeave?->end_date
                    ? \Carbon\Carbon::parse($latestLeave->end_date)->format('Y-m-d')
                    : '',
            ],
        ];

        if ($detail) {
            $row += [
                'gender' => $this->gender,
                'phone' => $this->phone ?? '',
                'email' => $this->email ?? '',
                'working_hours' => self::formatHours($this->workingHours),
                'services' => $this->services
                    ->map->toApiArray()
                    ->values()
                    ->all(),
            ];
        }

        return $row;
    }
}