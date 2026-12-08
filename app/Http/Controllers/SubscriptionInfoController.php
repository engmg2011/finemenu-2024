<?php

namespace App\Http\Controllers;

use App\Billing\PlanGate;
use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Models\Business;
use App\Models\Plan;
use App\Services\BusinessAccess;

/** Plans on offer (public) and a business's own current plan (its staff). */
class SubscriptionInfoController extends Controller
{
    public function plans()
    {
        return response()->json(Plan::where('is_public', true)->where('is_active', true)->orderBy('price')->get());
    }

    public function current($businessId)
    {
        $business = Business::findOrFail($businessId);
        if (!BusinessAccess::can(request()->user(), $business->id, PermissionServices::Business, PermissionActions::Read))
            abort(403, "You don't have permission to see this business's plan");

        $subscription = $business->subscription()->with('plan')->first();
        return response()->json([
            'business_status' => $business->status,
            'subscription' => $subscription ? [
                'status' => $subscription->status,
                'plan' => $subscription->plan,
                'trial_ends_at' => $subscription->trial_ends_at,
                'current_period_end' => $subscription->current_period_end,
                'ends_at' => $subscription->endsAt(),
                'canceled_at' => $subscription->canceled_at,
                'past_due_at' => $subscription->past_due_at,
            ] : null,
            // covered | grace (warn: suspended at suspends_at) | lapsed
            'coverage' => app(\App\Billing\BillingLifecycle::class)->coverage($subscription),
            // {"branches": {"limit": 3, "used": 1}, ...}; a null limit is unlimited
            'usage' => app(PlanGate::class)->usageReport($business->id),
        ]);
    }
}
