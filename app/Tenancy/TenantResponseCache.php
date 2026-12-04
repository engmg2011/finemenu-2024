<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\Cache;

/**
 * Per-business generation number for the response cache.
 *
 * TenantCacheProfile puts the current business's generation into every cache key, so bumping
 * it makes that business's cached responses unreachable (they expire on their own) while
 * other businesses keep theirs. Works on any cache store; no cache tags needed.
 */
final class TenantResponseCache
{
    private static function store()
    {
        return Cache::store(config('responsecache.cache_store'));
    }

    private static function key(int $businessId): string
    {
        return "responsecache-tenant-generation:$businessId";
    }

    public static function generation(int $businessId): int
    {
        return (int) self::store()->get(self::key($businessId), 1);
    }

    public static function clear(int $businessId): void
    {
        self::store()->forever(self::key($businessId), self::generation($businessId) + 1);
    }
}
