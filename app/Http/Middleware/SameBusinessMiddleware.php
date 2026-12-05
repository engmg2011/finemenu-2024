<?php

namespace App\Http\Middleware;

use App\Services\BusinessAccess;
use App\Tenancy\BusinessStatusGate;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps business users inside their own business.
 *
 * The business is the first parameter after `business/` in the route URI, whatever it is
 * called ({businessId}, {id} or {modelId}). Reading only {businessId} used to skip
 * routes such as POST business/{id} and business/{modelId}/settings.
 * A branch in the URI (the parameter after `branches/`) must belong to that business.
 * Platform admins may access any business.
 * Sets TenantContext for the rest of the request (see BelongsToTenant).
 */
class SameBusinessMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();
        if (!$user) {
            abort(401, 'Unauthenticated.');
        }

        $route = $request->route();
        $businessId = BusinessAccess::routeParamAfter($route, 'business');
        if ($businessId !== null) {
            if (!BusinessAccess::isAdmin($user) && (int) $user->business_id !== $businessId) {
                abort(403, "you don't have permission to access this resource");
            }
            $branchId = BusinessAccess::routeParamAfter($route, 'branches');
            if ($branchId !== null) {
                BusinessAccess::assertBranchInBusiness($branchId, $businessId);
            }
            BusinessStatusGate::check($businessId, $request, true);
            if (!BusinessAccess::isAdmin($user)) {
                app(\App\Billing\PlanGate::class)->assertRouteAllowed($businessId, $route);
            }
            // From here on, models using BelongsToTenant only see this business's rows
            TenantContext::set($businessId);
            try {
                return $next($request);
            } finally {
                TenantContext::clear();
            }
        }
        return $next($request);
    }

}
