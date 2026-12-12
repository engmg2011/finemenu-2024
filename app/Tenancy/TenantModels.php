<?php

namespace App\Tenancy;

/** Models that use BelongsToTenant (own a business_id column). */
final class TenantModels
{
    public const SCOPED = [
        \App\Models\Branch::class, \App\Models\Menu::class, \App\Models\Category::class, \App\Models\Item::class,
        \App\Models\Reservation::class, \App\Models\Invoice::class, \App\Models\Holiday::class,
        \App\Models\Coupon::class, \App\Models\LandingPage::class, \App\Models\Audit::class, \App\Models\Area::class,
        \App\Models\DietPlan::class, \App\Models\DietPlanSubscription::class, \App\Models\Bookmark::class,
        \App\Models\Order::class, \App\Models\Seat::class, \App\Models\BusinessSubscription::class,
        \App\Models\Page::class,
    ];

    /** Models using BelongsToTenantThroughParent (owned through the record they're attached to). */
    public const THROUGH_PARENT = [
        \App\Models\Service::class, \App\Models\Event::class, \App\Models\Content::class, \App\Models\Price::class,
        \App\Models\Addon::class, \App\Models\Discount::class, \App\Models\Setting::class, \App\Models\Media::class,
        \App\Models\Locales::class,
    ];

    /** Models using BelongsToTenantThroughOwner (owned through a tenant-scoped belongsTo parent). */
    public const THROUGH_OWNER = [
        \App\Models\CouponCode::class, \App\Models\CouponRedemption::class, \App\Models\LandingPageWidget::class,
    ];

    /** Types owned by one business (directly or through a parent). Anything else is platform level. */
    public static function ownedTypes(): array
    {
        return array_merge(self::SCOPED, self::THROUGH_PARENT, self::THROUGH_OWNER,
            [\App\Models\Business::class, \App\Models\User::class, \App\Models\OrderLine::class]);
    }
}
