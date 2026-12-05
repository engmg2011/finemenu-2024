<?php

namespace App\Billing;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Item;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Routing\Route;

/**
 * What a business's plan allows: limits (branches, staff, items) and modules (features).
 *
 * A business with no subscription, or a subscription with no plan (a trial without
 * SAAS_TRIAL_PLAN, a business an admin created) has no limits and every module.
 * Callers skip platform admins. Bound per request (scoped), so plans are read once.
 */
class PlanGate
{
    /** URI segment => feature a plan must include for routes under it. */
    public const FEATURE_SEGMENTS = [
        'reservations' => Plan::FEATURE_RESERVATIONS,
        'orders' => Plan::FEATURE_ORDERS,
        'coupons' => Plan::FEATURE_COUPONS,
        'landing-pages' => Plan::FEATURE_LANDING_PAGES,
        'diet-plans' => Plan::FEATURE_DIET_PLANS,
        'diet-plan-subscriptions' => Plan::FEATURE_DIET_PLANS,
    ];

    /** @var array<int, Plan|null> */
    private array $plans = [];

    public function plan(int $businessId): ?Plan
    {
        if (!array_key_exists($businessId, $this->plans)) {
            $this->plans[$businessId] = Business::find($businessId)?->subscription()->with('plan')->first()?->plan;
        }
        return $this->plans[$businessId];
    }

    public function usage(int $businessId, string $key): int
    {
        return match ($key) {
            'branches' => Branch::withoutGlobalScopes()->where('business_id', $businessId)->count(),
            'items' => Item::withoutGlobalScopes()->where('business_id', $businessId)->count(),
            'staff' => self::staffQuery($businessId)->count(),
        };
    }

    /** Employees and dashboard users of the business, without the owner. */
    public static function staffQuery(int $businessId)
    {
        $ownerId = Business::whereKey($businessId)->value('user_id');
        return User::where('business_id', $businessId)->whereNull('deleted_at')
            ->where(fn($q) => $q->where('is_employee', true)->orWhere('dashboard_access', true))
            ->when($ownerId, fn($q) => $q->where('id', '!=', $ownerId));
    }

    /** @return array<string, array{limit: int|null, used: int}> */
    public function usageReport(int $businessId): array
    {
        $plan = $this->plan($businessId);
        $report = [];
        foreach (Plan::LIMITS as $key) {
            $report[$key] = ['limit' => $plan?->limit($key), 'used' => $this->usage($businessId, $key)];
        }
        return $report;
    }

    /** 403 plan_limit_reached when one more `$key` would go over the plan's limit. */
    public function assertCanAdd(int $businessId, string $key): void
    {
        $limit = $this->plan($businessId)?->limit($key);
        if ($limit === null) {
            return;
        }
        $used = $this->usage($businessId, $key);
        if ($used >= $limit) {
            throw new HttpResponseException(response()->json([
                'message' => "Your plan allows $limit $key. Upgrade to add more.",
                'code' => 'plan_limit_reached', 'limit_key' => $key, 'limit' => $limit, 'used' => $used,
            ], 403));
        }
    }

    /** 403 plan_feature_unavailable when the route belongs to a module the plan doesn't include. */
    public function assertRouteAllowed(int $businessId, ?Route $route): void
    {
        $plan = $this->plan($businessId);
        if (!$plan || $plan->features === null || !$route) {
            return;
        }
        foreach (explode('/', $route->uri()) as $segment) {
            $feature = self::FEATURE_SEGMENTS[$segment] ?? null;
            if ($feature !== null && !$plan->hasFeature($feature)) {
                throw new HttpResponseException(response()->json([
                    'message' => 'This feature is not included in your plan.',
                    'code' => 'plan_feature_unavailable', 'feature' => $feature,
                ], 403));
            }
        }
    }
}
