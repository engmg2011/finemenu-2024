<?php

namespace App\Tenancy;

use Illuminate\Http\Request;
use Spatie\ResponseCache\CacheProfiles\CacheAllSuccessfulGetRequests;

/**
 * Response cache keys include the tenant and its cache generation (TenantResponseCache),
 * so one business's menu can be cleared without clearing everyone's.
 */
class TenantCacheProfile extends CacheAllSuccessfulGetRequests
{
    public function useCacheNameSuffix(Request $request): string
    {
        $suffix = parent::useCacheNameSuffix($request);
        $tenantId = TenantContext::id();
        if ($tenantId === null) {
            return $suffix;
        }
        return $suffix . '|tenant:' . $tenantId . ':' . TenantResponseCache::generation($tenantId);
    }
}
