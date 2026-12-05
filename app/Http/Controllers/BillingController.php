<?php

namespace App\Http\Controllers;

use App\Billing\Gateways\GatewayRegistry;
use App\Billing\SubscriptionSync;
use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Services\BusinessAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * A business pays for its plan through a gateway (PayPal now):
 *  1. checkout: the owner picks a plan and gets the gateway's approval URL;
 *  2. the gateway redirects back (return / cancel) and sends webhooks; both re-read the
 *     subscription from the gateway's API (SubscriptionSync), never trusting the request;
 *  3. cancel: stops renewal; the plan stays until the paid period ends.
 */
class BillingController extends Controller
{
    public function __construct(private SubscriptionSync $sync)
    {
    }

    private function authorizeBilling(Request $request, Business $business): void
    {
        if (!BusinessAccess::can($request->user(), $business->id, PermissionServices::Business, PermissionActions::Update))
            abort(403, "You don't have permission to manage this business's plan");
    }

    public function checkout(Request $request, $businessId)
    {
        $business = Business::findOrFail($businessId);
        $this->authorizeBilling($request, $business);
        $data = $request->validate([
            'plan' => ['required', 'string'],
            'provider' => ['sometimes', 'string', Rule::in(array_keys(GatewayRegistry::GATEWAYS))],
        ]);
        $plan = Plan::where('slug', $data['plan'])->where('is_active', true)->where('is_public', true)
            ->where('price', '>', 0)->first();
        if (!$plan)
            abort(422, 'This plan is not available');
        $gateway = GatewayRegistry::get($data['provider'] ?? 'paypal');
        if (!$gateway->supports($plan))
            abort(422, 'This plan can not be paid with ' . $gateway->name());

        $subscription = $business->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => BusinessSubscription::INCOMPLETE,
            'provider' => $gateway->name(),
        ]);
        try {
            $checkout = $gateway->createCheckout($subscription, $plan,
                route('billing.return', ['provider' => $gateway->name()]),
                route('billing.cancel', ['provider' => $gateway->name()]));
        } catch (\Throwable $e) {
            $subscription->delete();
            Log::error('Billing checkout failed', ['business' => $business->id, 'error' => $e->getMessage()]);
            abort(502, 'The payment provider is not available, try again later');
        }
        $subscription->forceFill(['provider_subscription_id' => $checkout['id']])->save();

        return response()->json(['approve_url' => $checkout['approve_url']]);
    }

    /** The owner approved the payment at the gateway (PayPal adds ?subscription_id=I-...). */
    public function returned(Request $request, string $provider)
    {
        $subscription = $this->findLocal($provider, (string) $request->query('subscription_id'));
        if (!$subscription) {
            return $this->backToDashboard('unknown');
        }
        try {
            $subscription = $this->sync->sync($subscription);
        } catch (\Throwable $e) {
            Log::warning('Billing return sync failed', ['id' => $subscription->id, 'error' => $e->getMessage()]);
            return $this->backToDashboard('pending'); // the webhook will finish it
        }
        return $this->backToDashboard($subscription->status === BusinessSubscription::ACTIVE ? 'success' : 'pending');
    }

    public function canceled(string $provider)
    {
        return $this->backToDashboard('canceled');
    }

    /** Gateway webhook: verified by the gateway, then the subscription is re-read from its API. */
    public function webhook(Request $request, string $provider)
    {
        abort_unless(isset(GatewayRegistry::GATEWAYS[$provider]), 404);
        try {
            $remoteId = GatewayRegistry::get($provider)->subscriptionIdFromWebhook($request);
        } catch (\Throwable $e) {
            Log::warning('Rejected billing webhook', ['provider' => $provider, 'error' => $e->getMessage()]);
            return response()->json(['message' => 'Invalid webhook'], 400);
        }
        $subscription = $remoteId ? $this->findLocal($provider, $remoteId) : null;
        if ($subscription) {
            $this->sync->sync($subscription); // a failure is a 500: the gateway retries
        }
        return response()->json(['received' => true]);
    }

    /** Stop renewing the current paid subscription; it stays until the end of the paid period. */
    public function cancel(Request $request, $businessId)
    {
        $business = Business::findOrFail($businessId);
        $this->authorizeBilling($request, $business);
        $subscription = $business->subscription;
        if (!$subscription || !$subscription->provider_subscription_id
            || !in_array($subscription->status, [BusinessSubscription::ACTIVE, BusinessSubscription::PAST_DUE], true))
            abort(422, 'There is no paid subscription to cancel');

        try {
            GatewayRegistry::get($subscription->provider)
                ->cancel($subscription->provider_subscription_id, (string) $request->input('reason', 'Canceled by the business'));
        } catch (\Throwable $e) {
            Log::error('Billing cancel failed', ['id' => $subscription->id, 'error' => $e->getMessage()]);
            abort(502, 'The payment provider is not available, try again later');
        }
        $subscription->forceFill(['status' => BusinessSubscription::CANCELED, 'canceled_at' => now()])->save();

        return response()->json([
            'status' => $subscription->status,
            'ends_at' => $subscription->current_period_end, // access until then
        ]);
    }

    private function findLocal(string $provider, string $remoteId): ?BusinessSubscription
    {
        if (!isset(GatewayRegistry::GATEWAYS[$provider]) || $remoteId === '') {
            return null;
        }
        return BusinessSubscription::withoutTenantScope()
            ->where('provider', $provider)->where('provider_subscription_id', $remoteId)->first();
    }

    private function backToDashboard(string $result)
    {
        $url = config('saas.billing_return_url');
        return redirect()->away($url . (str_contains($url, '?') ? '&' : '?') . 'billing=' . $result);
    }
}
