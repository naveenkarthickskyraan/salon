<?php

namespace App\Http\Controllers\Api\Partner\Concerns;

use App\Models\Salon;
use Illuminate\Http\Request;
use App\Models\Partner;

trait ResolvesSalon
{
    /**
     * The salon must belong to the logged-in partner. Anything else is a 404,
     * so one partner can never read or change another partner's salon.
     */
  protected function ownedSalon(Request $request, int $salonId): Salon
    {
        $user  = $request->user();
        $salon = Salon::findOrFail($salonId);

        $allowed = $user->role === Partner::ROLE_MANAGER
            ? ($user->is_active && (int) $user->managed_salon_id === (int) $salon->id)
            : (int) $salon->partner_id === (int) $user->id;

        abort_unless($allowed, 404, 'Salon not found');

        return $salon;
    }
}
