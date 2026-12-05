<?php

namespace App\Billing\Gateways;

use App\Models\BusinessSubscription;
use App\Models\Plan;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * PayPal Subscriptions (REST v1). Each Plan needs a PayPal billing plan id in
 * provider_ids.paypal (created in the PayPal dashboard, priced in a PayPal currency: no KWD).
 * Credentials: config('services.paypal').
 */
class PayPalGateway implements SubscriptionGateway
{
    /** PayPal subscription status => ours. */
    private const STATUS_MAP = [
        'APPROVAL_PENDING' => BusinessSubscription::INCOMPLETE,
        'APPROVED' => BusinessSubscription::INCOMPLETE,
        'ACTIVE' => BusinessSubscription::ACTIVE,
        'SUSPENDED' => BusinessSubscription::PAST_DUE,
        'CANCELLED' => BusinessSubscription::CANCELED,
        'EXPIRED' => BusinessSubscription::CANCELED,
    ];

    /** Webhook events that change a subscription; anything else is ignored. */
    private const EVENTS = [
        'BILLING.SUBSCRIPTION.ACTIVATED', 'BILLING.SUBSCRIPTION.RE-ACTIVATED', 'BILLING.SUBSCRIPTION.UPDATED',
        'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.EXPIRED',
        'BILLING.SUBSCRIPTION.PAYMENT.FAILED', 'PAYMENT.SALE.COMPLETED',
    ];

    public function name(): string
    {
        return 'paypal';
    }

    public function supports(Plan $plan): bool
    {
        return $this->configured() && $plan->providerId('paypal') !== null;
    }

    public function createCheckout(BusinessSubscription $subscription, Plan $plan, string $returnUrl, string $cancelUrl): array
    {
        $response = $this->api()->post('/v1/billing/subscriptions', [
            'plan_id' => $plan->providerId('paypal'),
            'custom_id' => (string) $subscription->id,
            'application_context' => [
                'brand_name' => config('services.paypal.brand_name'),
                'user_action' => 'SUBSCRIBE_NOW',
                'shipping_preference' => 'NO_SHIPPING',
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
            ],
        ])->throw()->json();

        $approve = collect($response['links'] ?? [])->firstWhere('rel', 'approve')['href'] ?? null;
        if (empty($response['id']) || !$approve) {
            throw new RuntimeException('PayPal did not return a subscription id and approval link');
        }
        return ['id' => $response['id'], 'approve_url' => $approve];
    }

    public function fetch(string $gatewaySubscriptionId): array
    {
        $remote = $this->api()->get('/v1/billing/subscriptions/' . rawurlencode($gatewaySubscriptionId))->throw()->json();
        $next = $remote['billing_info']['next_billing_time'] ?? null;
        return [
            'status' => self::STATUS_MAP[$remote['status'] ?? ''] ?? BusinessSubscription::INCOMPLETE,
            'current_period_end' => $next ? Carbon::parse($next) : null,
        ];
    }

    public function cancel(string $gatewaySubscriptionId, string $reason): void
    {
        $this->api()->post('/v1/billing/subscriptions/' . rawurlencode($gatewaySubscriptionId) . '/cancel',
            ['reason' => mb_substr($reason, 0, 128)])->throw();
    }

    public function subscriptionIdFromWebhook(Request $request): ?string
    {
        $raw = $request->getContent();
        $event = json_decode($raw, true);
        if (!is_array($event) || !$this->configured() || !config('services.paypal.webhook_id')) {
            throw new RuntimeException('Unverifiable PayPal webhook');
        }

        // PayPal checks the signature against the event exactly as it was sent: embed the raw body
        $headers = [
            'auth_algo' => $request->header('PAYPAL-AUTH-ALGO'),
            'cert_url' => $request->header('PAYPAL-CERT-URL'),
            'transmission_id' => $request->header('PAYPAL-TRANSMISSION-ID'),
            'transmission_sig' => $request->header('PAYPAL-TRANSMISSION-SIG'),
            'transmission_time' => $request->header('PAYPAL-TRANSMISSION-TIME'),
            'webhook_id' => config('services.paypal.webhook_id'),
        ];
        if (in_array(null, $headers, true)) {
            throw new RuntimeException('PayPal webhook signature headers missing');
        }
        $body = substr(json_encode($headers), 0, -1) . ',"webhook_event":' . $raw . '}';
        $verification = $this->api()->withBody($body, 'application/json')
            ->post('/v1/notifications/verify-webhook-signature')->throw()->json();
        if (($verification['verification_status'] ?? null) !== 'SUCCESS') {
            throw new RuntimeException('PayPal webhook signature is invalid');
        }

        if (!in_array($event['event_type'] ?? null, self::EVENTS, true)) {
            return null;
        }
        $resource = $event['resource'] ?? [];
        return $event['event_type'] === 'PAYMENT.SALE.COMPLETED'
            ? ($resource['billing_agreement_id'] ?? null)
            : ($resource['id'] ?? null);
    }

    private function configured(): bool
    {
        return config('services.paypal.client_id') && config('services.paypal.client_secret');
    }

    private function baseUrl(): string
    {
        return config('services.paypal.mode') === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    }

    private function api(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())->acceptJson()->timeout(20)->withToken($this->accessToken());
    }

    private function accessToken(): string
    {
        $key = 'paypal:token:' . md5($this->baseUrl() . config('services.paypal.client_id'));
        $cached = Cache::get($key);
        if ($cached) {
            return $cached;
        }
        $response = Http::baseUrl($this->baseUrl())->asForm()->acceptJson()->timeout(20)
            ->withBasicAuth(config('services.paypal.client_id'), config('services.paypal.client_secret'))
            ->post('/v1/oauth2/token', ['grant_type' => 'client_credentials'])->throw()->json();
        $token = $response['access_token'] ?? throw new RuntimeException('PayPal returned no access token');
        Cache::put($key, $token, max(60, (int) ($response['expires_in'] ?? 3600) - 300));
        return $token;
    }
}
