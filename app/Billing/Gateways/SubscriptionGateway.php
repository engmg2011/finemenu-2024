<?php

namespace App\Billing\Gateways;

use App\Models\BusinessSubscription;
use App\Models\Plan;
use Illuminate\Http\Request;

/**
 * A payment gateway that bills business subscriptions (PayPal now; Hesabe or others later).
 * Billing code only talks to this interface; GatewayRegistry picks the implementation by name.
 */
interface SubscriptionGateway
{
    public function name(): string;

    /** Whether the gateway is configured and the plan can be sold through it. */
    public function supports(Plan $plan): bool;

    /**
     * Start a subscription for the (incomplete) local row. Returns the gateway's subscription id
     * and the URL the owner must visit to approve the payment.
     *
     * @return array{id: string, approve_url: string}
     */
    public function createCheckout(BusinessSubscription $subscription, Plan $plan, string $returnUrl, string $cancelUrl): array;

    /**
     * The subscription as the gateway sees it, mapped to our terms.
     *
     * @return array{status: string, current_period_end: ?\Illuminate\Support\Carbon}
     */
    public function fetch(string $gatewaySubscriptionId): array;

    public function cancel(string $gatewaySubscriptionId, string $reason): void;

    /**
     * Check the webhook really comes from the gateway and return the gateway subscription id it is
     * about, or null for an event to ignore. Throws on a forged / unverifiable request.
     */
    public function subscriptionIdFromWebhook(Request $request): ?string;
}
