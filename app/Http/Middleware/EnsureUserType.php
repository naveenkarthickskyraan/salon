<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use App\Models\Partner;
use Closure;
use Illuminate\Http\Request;

/**
 * auth:sanctum accepts a token from ANY model that uses HasApiTokens.
 * This makes sure a partner token can only open partner routes and a customer token only customer routes.
 *
 * Usage: ->middleware(['auth:sanctum', 'user.type:partner'])
 */
class EnsureUserType
{
    public function handle(Request $request, Closure $next, string $type)
    {
        $allowed = match ($type) {
            'partner'  => Partner::class,
            'customer' => Customer::class,
            default    => null,
        };

        if (!$allowed || !($request->user() instanceof $allowed)) {
            return response()->json(['status' => false, 'message' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}