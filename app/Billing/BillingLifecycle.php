<?php

namespace App\Billing;

use App\Constants\BusinessStatus;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Tenancy\TenantResponseCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * What happens when a business stops being covered by its subscription (a trial ends, a payment
 * fails, a cancelled period runs out):
 *  - covered: nothing;
 *  - grace: config('saas.grace_days') more days of normal use (the dashboard shows a warning);
 *  - lapsed: the business is suspended, and billing_suspended_at marks it as our doing.
 * Once it is covered again (it paid, or an admin gave it a plan) a suspension we made is lifted.
 * A suspension or closure an admin set is never touched.
 */
class BillingLifecycle
{
    public const COVERED = 'covered';
    public const GRACE = 'grace';
    public const LAPSED = 'lapsed';

    public const SUSPENDED = 'suspended';
    public const REACTIVATED = 'reactivated';

    public const SUSPEND_REASON = 'Subscription not paid';

    /** The business's current subscription (the latest that isn't an unapproved checkout). */
    public function currentSubscription(int $businessId): ?BusinessSubscription
    {
        return BusinessSubscription::withoutTenantScope()->where('business_id', $businessId)
            ->where('status', '!=', BusinessSubscription::INCOMPLETE)->orderByDesc('id')->first();
    }

    /** When coverage ended or will end; null = it doesn't (or billing doesn't manage this business). */
    public function lapsesAt(?BusinessSubscription $subscription): ?Carbon
    {
        if (!$subscription) {
            return null; // no subscription at all: not under billing
        }
        return match ($subscription->status) {
            BusinessSubscription::TRIALING => $subscription->trial_ends_at,
            // A gateway tells us when a payment fails (past_due); a manual one runs to its end date
            BusinessSubscription::ACTIVE => $subscription->provider === BusinessSubscription::PROVIDER_MANUAL
                ? $subscription->current_period_end : null,
            BusinessSubscription::PAST_DUE => $subscription->past_due_at ?? $subscription->current_period_end ?? $subscription->updated_at,
            BusinessSubscription::CANCELED => $subscription->current_period_end ?? $subscription->canceled_at ?? $subscription->updated_at,
            default => null,
        };
    }

    public function graceDays(): int
    {
        return max(0, (int) config('saas.grace_days', 7));
    }

    /** ['state' => covered|grace|lapsed, 'lapses_at' => ?Carbon, 'suspends_at' => ?Carbon] */
    public function coverage(?BusinessSubscription $subscription): array
    {
        $lapsesAt = $this->lapsesAt($subscription);
        $suspendsAt = $lapsesAt?->copy()->addDays($this->graceDays());
        $state = match (true) {
            $lapsesAt === null || $lapsesAt->isFuture() => self::COVERED,
            $suspendsAt->isFuture() => self::GRACE,
            default => self::LAPSED,
        };
        return ['state' => $state, 'lapses_at' => $lapsesAt, 'suspends_at' => $suspendsAt];
    }

    /** Brings the business's status in line with its coverage; returns what changed, if anything. */
    public function apply(Business $business): ?string
    {
        if ($business->status === BusinessStatus::CLOSED) {
            return null;
        }
        $subscription = $this->currentSubscription($business->id);
        $state = $this->coverage($subscription)['state'];
        $operating = in_array($business->status ?? BusinessStatus::ACTIVE, BusinessStatus::OPERATING, true);

        if ($state === self::LAPSED && $operating) {
            $business->forceFill([
                'status' => BusinessStatus::SUSPENDED,
                'status_reason' => self::SUSPEND_REASON,
                'status_changed_at' => now(),
                'billing_suspended_at' => now(),
            ])->save();
            TenantResponseCache::clear($business->id);
            Log::info('Business suspended for an unpaid subscription', ['business' => $business->id]);
            return self::SUSPENDED;
        }

        $paying = $subscription?->status === BusinessSubscription::ACTIVE;
        if ($state !== self::LAPSED && $business->status === BusinessStatus::SUSPENDED && $business->billing_suspended_at) {
            $business->forceFill([
                'status' => $subscription?->status === BusinessSubscription::TRIALING ? BusinessStatus::TRIAL : BusinessStatus::ACTIVE,
                'status_reason' => null,
                'status_changed_at' => now(),
                'billing_suspended_at' => null,
            ])->save();
            TenantResponseCache::clear($business->id);
            Log::info('Business reactivated: its subscription is covered again', ['business' => $business->id]);
            return self::REACTIVATED;
        }

        // A trial that started paying
        if ($paying && $business->status === BusinessStatus::TRIAL) {
            $business->forceFill(['status' => BusinessStatus::ACTIVE, 'status_changed_at' => now()])->save();
        }
        return null;
    }
}
