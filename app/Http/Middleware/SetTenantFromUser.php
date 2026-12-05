<?php

namespace App\Http\Middleware;

use App\Services\BusinessAccess;
use App\Tenancy\BusinessStatusGate;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tenant for authenticated routes that don't name a business in the URL (api/menu/{id},
 * api/events/{id}, ...): a business user acts for their own business. Platform admins and
 * users without a business get no tenant. An already set tenant is kept.
 */
class SetTenantFromUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();
        if (!$user || TenantContext::active() || !$user->business_id || BusinessAccess::isAdmin($user)) {
            return $next($request);
        }
        BusinessStatusGate::check((int) $user->business_id, $request, true);
        app(\App\Billing\PlanGate::class)->assertRouteAllowed((int) $user->business_id, $request->route());
        return TenantContext::run((int) $user->business_id, fn() => $next($request));
    }
}
