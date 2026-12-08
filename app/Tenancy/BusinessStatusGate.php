<?php

namespace App\Tenancy;

use App\Constants\BusinessStatus;
use App\Models\Business;
use App\Services\BusinessAccess;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * Blocks requests to a business that is not operating (see BusinessStatus), from the
 * middlewares that set the tenant. Platform admins pass.
 *  - public / customer routes: suspended -> 403 business_suspended, closed -> 404;
 *  - staff routes: suspended -> reads and billing (pay / cancel the plan) allowed, other writes 403
 *    business_suspended; closed -> 403 business_closed.
 */
final class BusinessStatusGate
{
    public static function check(int $businessId, Request $request, bool $staff): void
    {
        $user = auth('sanctum')->user();
        if ($user && BusinessAccess::isAdmin($user)) {
            return;
        }
        $business = Business::find($businessId);
        if (!$business || $business->isOperating()) {
            return; // a missing business is the caller's 404
        }

        if ($business->status === BusinessStatus::CLOSED) {
            if (!$staff) {
                abort(404, 'Business not found');
            }
            self::deny('business_closed', 'This business is closed.');
        }
        // suspended
        if ($staff && ($request->isMethodSafe() || self::isBillingRoute($request))) {
            return;
        }
        self::deny('business_suspended', 'This business is currently unavailable.');
    }

    /** The owner of a suspended business can still pay for (or cancel) its plan. */
    private static function isBillingRoute(Request $request): bool
    {
        return $request->is('api/business/*/subscription/*');
    }

    private static function deny(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message, 'code' => $code], 403));
    }
}
