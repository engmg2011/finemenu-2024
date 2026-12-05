<?php

namespace App\Http\Middleware;

use App\Billing\PlanGate;
use App\Models\User;
use App\Services\BusinessAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On routes that add a counted resource: `plan.limit:branches`, `plan.limit:items`, `plan.limit:staff`.
 * The business is the one in the URL (after `business/`). Platform admins pass.
 * For staff, only a request that makes someone an employee / dashboard user counts:
 * creating such a user, or turning an existing non-staff user into one.
 */
class EnforcePlanLimit
{
    public function handle(Request $request, Closure $next, string $key): Response
    {
        $businessId = BusinessAccess::routeParamAfter($request->route(), 'business');
        $user = auth('sanctum')->user();
        if ($businessId === null || ($user && BusinessAccess::isAdmin($user))) {
            return $next($request);
        }
        if ($key === 'staff' && !$this->addsStaff($request)) {
            return $next($request);
        }
        app(PlanGate::class)->assertCanAdd($businessId, $key);
        return $next($request);
    }

    private function addsStaff(Request $request): bool
    {
        $makesStaff = filter_var($request->input('is_employee'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('dashboard_access'), FILTER_VALIDATE_BOOLEAN);
        if (!$makesStaff) {
            return false;
        }
        $targetId = $request->route('modelId'); // update route; null when creating
        if ($targetId === null) {
            return true;
        }
        $target = User::find($targetId);
        return !$target || (!$target->is_employee && !$target->dashboard_access);
    }
}
