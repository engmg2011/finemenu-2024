<?php

namespace App\Billing;

use App\Billing\Gateways\GatewayRegistry;
use App\Models\Business;
use App\Models\BusinessSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Brings a local subscription in line with its gateway. Always reads the state from the
 * gateway's API (never from a webhook body or a redirect), so it is safe to call from both and
 * any number of times.
 */
class SubscriptionSync
{
    public function __construct(private BillingLifecycle $lifecycle)
    {
    }

    public function sync(BusinessSubscription $subscription): BusinessSubscription
    {
        $gateway = GatewayRegistry::get($subscription->provider);
        $remote = $gateway->fetch($subscription->provider_subscription_id);

        $replaced = DB::transaction(function () use ($subscription, $remote) {
            $subscription = BusinessSubscription::withoutTenantScope()->lockForUpdate()->findOrFail($subscription->id);
            $wasActive = $subscription->status === BusinessSubscription::ACTIVE;
            $subscription->status = $remote['status'];
            if ($remote['current_period_end']) {
                $subscription->current_period_end = $remote['current_period_end'];
            }
            if ($remote['status'] === BusinessSubscription::ACTIVE && !$wasActive && !$subscription->current_period_start) {
                $subscription->current_period_start = now();
            }
            if ($remote['status'] === BusinessSubscription::CANCELED && !$subscription->canceled_at) {
                $subscription->canceled_at = now();
            }
            if ($remote['status'] === BusinessSubscription::PAST_DUE) {
                $subscription->past_due_at ??= now();
            } else {
                $subscription->past_due_at = null;
            }
            $subscription->save();

            if ($remote['status'] !== BusinessSubscription::ACTIVE || $wasActive) {
                return [];
            }
            // Newly paid: an older paid subscription (plan change) ends
            return BusinessSubscription::withoutTenantScope()
                ->where('business_id', $subscription->business_id)->where('id', '<', $subscription->id)
                ->whereNotNull('provider_subscription_id')
                ->whereIn('status', [BusinessSubscription::ACTIVE, BusinessSubscription::PAST_DUE])
                ->get()->all();
        });

        foreach ($replaced as $old) {
            try {
                GatewayRegistry::get($old->provider)->cancel($old->provider_subscription_id, 'Replaced by a new plan');
            } catch (\Throwable $e) {
                Log::warning('Could not cancel replaced subscription at the gateway', ['id' => $old->id, 'error' => $e->getMessage()]);
            }
            $old->forceFill(['status' => BusinessSubscription::CANCELED, 'canceled_at' => now()])->save();
        }

        // A trial that paid becomes active, a business we suspended for not paying is reactivated
        $this->lifecycle->apply(Business::findOrFail($subscription->business_id));

        return $subscription->fresh();
    }
}
