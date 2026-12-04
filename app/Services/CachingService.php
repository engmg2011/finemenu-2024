<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Menu;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResponseCache;
use Carbon\Carbon;
use Spatie\ResponseCache\ResponseCache;

class CachingService
{
    public function __construct(public ResponseCache $responseCache)
    {
    }

    /**
     * Invalidate cached menus after a menu-related change.
     *
     * When the business is known (argument, current tenant, or the category's business) only
     * that business's cached responses are dropped and only its menus get a new
     * last_updated_at. Otherwise (platform-level changes) everything is cleared, as before.
     */
    public function clearMenuCache($category_id = null, $business_id = null)
    {
        $businessId = $this->resolveBusinessId($category_id, $business_id);

        if ($businessId === null) {
            $this->responseCache->clear();
            TenantContext::withoutTenant(fn() => Menu::query()->update(['last_updated_at' => Carbon::now()]));
            return;
        }

        TenantResponseCache::clear($businessId);
        Menu::withoutTenantScope()->where('business_id', $businessId)->update(['last_updated_at' => Carbon::now()]);
    }

    private function resolveBusinessId($categoryId, $businessId): ?int
    {
        if ($businessId)
            return (int) $businessId;
        if (TenantContext::active())
            return TenantContext::id();
        if ($categoryId) {
            $category = Category::withoutTenantScope()->with('menu')->find($categoryId);
            $id = $category?->business_id ?? $category?->menu?->business_id;
            return $id === null ? null : (int) $id;
        }
        return null;
    }
}
