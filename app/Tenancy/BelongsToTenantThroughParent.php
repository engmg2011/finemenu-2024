<?php

namespace App\Tenancy;

use App\Models\Business;
use App\Models\OrderLine;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For polymorphic children (prices, discounts, addons, services, events, contents) that belong
 * to a business only through the record they are attached to (an item, category, order, ...).
 *
 * The using model declares the morph name and the parent types it can have:
 *     protected static string $tenantParent = 'priceable';
 *     protected static array $tenantParentTypes = [Item::class, Order::class, ...];
 *
 * While a tenant is set:
 *  - queries return rows attached to platform records (packages, features, ...) and rows whose
 *    declared parent belongs to the tenant; rows attached to any other business-owned type
 *    are hidden (safe by default);
 *  - a row can't be saved onto a parent of another business (404).
 *
 * Parents that are themselves such children (a price of an addon) are followed one more
 * level with their own scope switched off, so building the query can't recurse.
 */
trait BelongsToTenantThroughParent
{
    public static function tenantParentRelation(): string
    {
        return static::$tenantParent;
    }

    public static function tenantParentTypes(): array
    {
        return static::$tenantParentTypes;
    }

    public static function bootBelongsToTenantThroughParent(): void
    {
        static::addGlobalScope('tenant-parent', function (Builder $query) {
            $tenantId = TenantContext::id();
            if ($tenantId === null) {
                return;
            }
            $column = $query->getModel()->qualifyColumn(static::tenantParentRelation() . '_type');
            $query->where(fn(Builder $where) => static::constrainParents($where, $column, $tenantId, false));
        });

        static::saving(function (Model $model) {
            $tenantId = TenantContext::id();
            $relation = static::tenantParentRelation();
            $type = $model->{"{$relation}_type"};
            if ($tenantId === null || !in_array($type, TenantModels::ownedTypes(), true)) {
                return; // no tenant, or a platform parent
            }
            $id = $model->{"{$relation}_id"};
            $owned = in_array($type, static::tenantParentTypes(), true) && match (true) {
                $type === Business::class => (int) $id === $tenantId,
                $type === User::class => User::whereKey($id)->where('business_id', $tenantId)->exists(),
                $type === OrderLine::class => OrderLine::whereKey($id)->whereHas('order')->exists(),
                default => $type::whereKey($id)->exists(), // tenant-scoped: foreign rows aren't found
            };
            if (!$owned) {
                abort(404, 'Parent record not found');
            }
        });
    }

    /** Rows whose parent is platform level, or one of the declared types owned by the tenant. */
    public static function constrainParents(Builder $where, string $typeColumn, int $tenantId, bool $nested): void
    {
        $relation = static::tenantParentRelation();
        $where->whereNotIn($typeColumn, TenantModels::ownedTypes());
        foreach (static::tenantParentTypes() as $type) {
            if ($nested && in_array($type, TenantModels::THROUGH_PARENT, true)) {
                continue; // two levels deep at most
            }
            $where->orWhereHasMorph($relation, [$type], function (Builder $parent) use ($type, $tenantId) {
                match (true) {
                    $type === Business::class => $parent->whereKey($tenantId),
                    $type === User::class => $parent->where('business_id', $tenantId),
                    $type === OrderLine::class => $parent->whereHas('order'), // orders are tenant-scoped
                    in_array($type, TenantModels::THROUGH_PARENT, true) => $parent->withoutGlobalScope('tenant-parent')
                        ->where(fn(Builder $w) => $type::constrainParents($w,
                            $parent->getModel()->qualifyColumn($type::tenantParentRelation() . '_type'), $tenantId, true)),
                    default => null, // a BelongsToTenant model: its own scope filters
                };
            });
        }
    }
}
