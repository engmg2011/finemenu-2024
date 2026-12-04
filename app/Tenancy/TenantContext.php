<?php

namespace App\Tenancy;

/**
 * The business (tenant) the current request acts for.
 *
 * Set by SameBusinessMiddleware on business routes and cleared when the request ends.
 * When no tenant is set (public pages, webapp, console commands, queued jobs) models
 * using BelongsToTenant are not filtered, which keeps those paths working as before.
 */
final class TenantContext
{
    private static ?int $businessId = null;

    public static function set(?int $businessId): void
    {
        self::$businessId = $businessId;
    }

    public static function clear(): void
    {
        self::$businessId = null;
    }

    public static function id(): ?int
    {
        return self::$businessId;
    }

    public static function active(): bool
    {
        return self::$businessId !== null;
    }

    /** Run $callback as $businessId (e.g. in a queued job), restoring the previous tenant after. */
    public static function run(?int $businessId, callable $callback): mixed
    {
        $previous = self::$businessId;
        self::$businessId = $businessId;
        try {
            return $callback();
        } finally {
            self::$businessId = $previous;
        }
    }

    /** Run $callback with tenant filtering switched off (platform-level work only). */
    public static function withoutTenant(callable $callback): mixed
    {
        return self::run(null, $callback);
    }
}
