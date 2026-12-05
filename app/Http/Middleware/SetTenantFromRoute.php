<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use App\Models\Business;
use App\Services\BusinessAccess;
use App\Tenancy\BusinessStatusGate;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tenant for public and customer (webapp) routes, taken from the URL.
 *
 * These routes are not limited to the business's own staff, so unlike
 * SameBusinessMiddleware there is no membership check: the URL names the business
 * whose data is being read or ordered from, and BelongsToTenant keeps every query to it.
 *  - business/{id}/...: the business must exist, a branches/{id} in the URL must be one
 *    of its branches (404 otherwise);
 *  - branches/{slug} (no business in the URL): the business of that branch.
 */
class SetTenantFromRoute
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $businessId = BusinessAccess::routeParamAfter($route, 'business');

        if ($businessId !== null) {
            if (!Business::whereKey($businessId)->exists()) {
                abort(404, 'Business not found');
            }
            $branchId = BusinessAccess::routeParamAfter($route, 'branches');
            if ($branchId !== null) {
                BusinessAccess::assertBranchInBusiness($branchId, $businessId);
            }
        } elseif ($route->hasParameter('slug') && str_contains($route->uri(), 'branches/{slug}')) {
            $businessId = Branch::where('slug', $route->parameter('slug'))->value('business_id');
            $businessId = $businessId === null ? null : (int) $businessId;
        }

        if ($businessId === null) {
            return $next($request);
        }
        BusinessStatusGate::check($businessId, $request, false);
        $user = auth('sanctum')->user();
        if (!$user || !BusinessAccess::isAdmin($user)) {
            app(\App\Billing\PlanGate::class)->assertRouteAllowed($businessId, $route);
        }
        return TenantContext::run($businessId, fn() => $next($request));
    }
}
