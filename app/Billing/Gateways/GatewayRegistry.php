<?php

namespace App\Billing\Gateways;

/** Subscription gateways by name. Add Hesabe (or another) here when it can bill subscriptions. */
final class GatewayRegistry
{
    public const GATEWAYS = [
        'paypal' => PayPalGateway::class,
    ];

    public static function get(string $name): SubscriptionGateway
    {
        $class = self::GATEWAYS[$name] ?? null;
        abort_if($class === null, 422, "Unknown payment provider: $name");
        return app($class);
    }
}
