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
 * Parents that are themselves such children (a translation of a price of an addon) are followed
 * with their own scope switched off, at most MAX_DEPTH levels, so building the query can't recurse.
 *
 * A user parent belongs to the tenant when it is one of its staff; users with no business
 * (customers, platform accounts) are not owned by any business, so their rows stay visible.
 */
trait BelongsToTenantThroughParent
{
    /** How many through-parent levels are followed; deeper chains are hidden. */
    private static int $tenantMaxDepth = 3;

    public static function tenantParentRelation(): string
    {
        return static::$tenantParent;
    }

    /** Prefix of the _type / _id columns; defaults to the relation name. */
    public static function tenantParentColumns(): string
    {
        return property_exists(static::class, 'tenantParentColumns') ? static::$tenantParentColumns : static::$tenantParent;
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
            $column = $query->getModel()->qualifyColumn(static::tenantParentColumns() . '_type');
            $only = static::requestedParentTypes($query, $column);
            $query->where(fn(Builder $where) => static::constrainParents($where, $column, $tenantId, 1, $only));
        });

        static::saving(function (Model $model) {
            $tenantId = TenantContext::id();
            $columns = static::tenantParentColumns();
            $type = $model->{"{$columns}_type"};
            if ($tenantId === null || !in_array($type, TenantModels::ownedTypes(), true)) {
                return; // no tenant, or a platform parent
            }
            $id = $model->{"{$columns}_id"};
            $owned = in_array($type, static::tenantParentTypes(), true) && match (true) {
                $type === Business::class => (int) $id === $tenantId,
                $type === User::class => User::whereKey($id)
                    ->where(fn($u) => $u->where('business_id', $tenantId)->orWhereNull('business_id'))->exists(),
                $type === OrderLine::class => OrderLine::whereKey($id)->whereHas('order')->exists(),
                default => $type::whereKey($id)->exists(), // tenant-scoped: foreign rows aren't found
            };
            if (!$owned) {
                abort(404, 'Parent record not found');
            }
        });
    }

    /**
     * Parent types the query is already limited to (a relation load adds `<morph>_type = X`),
     * so only those branches are built; null when the query doesn't say.
     */
    private static function requestedParentTypes(Builder $query, string $qualifiedColumn): ?array
    {
        return self::typesFromWheres($query->getQuery()->wheres, [$qualifiedColumn, static::tenantParentColumns() . '_type']);
    }

    private static function typesFromWheres(array $wheres, array $columns): ?array
    {
        // An OR anywhere in the group means one condition doesn't bind the rest. (Narrowing can only
        // hide rows, never show more, so this is about correctness, not isolation.)
        foreach ($wheres as $where) {
            if (($where['boolean'] ?? 'and') !== 'and') {
                return null;
            }
        }
        foreach ($wheres as $where) {
            if ($where['type'] === 'Nested') {
                $found = self::typesFromWheres($where['query']->wheres, $columns);
                if ($found !== null) {
                    return $found;
                }
                continue;
            }
            if (!in_array($where['column'] ?? null, $columns, true)) {
                continue;
            }
            if ($where['type'] === 'Basic' && $where['operator'] === '=') {
                return [$where['value']];
            }
            if ($where['type'] === 'In') {
                return array_values($where['values']);
            }
        }
        return null;
    }

    /** Rows whose parent is platform level, or one of the declared types owned by the tenant. */
    public static function constrainParents(Builder $where, string $typeColumn, int $tenantId, int $depth, ?array $only = null): void
    {
        $relation = static::tenantParentRelation();
        $where->whereNotIn($typeColumn, TenantModels::ownedTypes());
        $types = $only === null ? static::tenantParentTypes() : array_intersect(static::tenantParentTypes(), $only);
        foreach ($types as $type) {
            if ($depth >= self::$tenantMaxDepth && in_array($type, TenantModels::THROUGH_PARENT, true)) {
                continue; // bounded depth
            }
            $where->orWhereHasMorph($relation, [$type], function (Builder $parent) use ($type, $tenantId, $depth) {
                match (true) {
                    $type === Business::class => $parent->whereKey($tenantId),
                    $type === User::class => $parent->where(fn($u) => $u->where('business_id', $tenantId)->orWhereNull('business_id')),
                    $type === OrderLine::class => $parent->whereHas('order'), // orders are tenant-scoped
                    in_array($type, TenantModels::THROUGH_PARENT, true) => $parent->withoutGlobalScope('tenant-parent')
                        ->where(fn(Builder $w) => $type::constrainParents($w,
                            $parent->getModel()->qualifyColumn($type::tenantParentColumns() . '_type'), $tenantId, $depth + 1)),
                    default => null, // a BelongsToTenant model: its own scope filters
                };
            });
        }
    }
}
