<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For child rows that belong to a business only through a belongsTo parent that is itself
 * tenant-scoped (coupon codes of a coupon, widgets of a landing page).
 *
 * The using model declares the relation:
 *     protected static string $tenantOwner = 'coupon';
 *
 * While a tenant is set, queries only return rows whose parent is visible (the parent's own
 * scope does the filtering), and a row can't be saved onto another business's parent (404).
 */
trait BelongsToTenantThroughOwner
{
    public static function bootBelongsToTenantThroughOwner(): void
    {
        static::addGlobalScope('tenant-owner', function (Builder $query) {
            if (TenantContext::id() !== null) {
                $query->whereHas(static::$tenantOwner);
            }
        });

        static::saving(function (Model $model) {
            if (TenantContext::id() === null) {
                return;
            }
            $relation = $model->{static::$tenantOwner}();
            $key = $model->{$relation->getForeignKeyName()};
            if ($key === null || !$relation->getRelated()->newQuery()->whereKey($key)->exists()) {
                abort(404, 'Parent record not found');
            }
        });
    }
}
