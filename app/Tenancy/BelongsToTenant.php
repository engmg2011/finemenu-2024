<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For models owned by one business (a `business_id` column).
 *
 * While a tenant is set (TenantContext):
 *  - every query is limited to that tenant's rows, so a record of another business
 *    can't be found by id, listed, updated or deleted;
 *  - new rows get the tenant's business_id when none was given;
 *  - saving a row that belongs to another business is refused (403), which also stops
 *    moving a record to another business through mass assignment.
 *
 * Raw DB::table() queries are not covered.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            $tenantId = TenantContext::id();
            if ($tenantId !== null) {
                $query->where($query->getModel()->qualifyColumn(static::tenantColumn()), $tenantId);
            }
        });

        // `saving` runs before `creating`, so a new row without business_id passes here
        // and is then filled below.
        static::saving(function (Model $model) {
            $tenantId = TenantContext::id();
            $column = static::tenantColumn();
            if ($tenantId !== null && $model->{$column} !== null && (int) $model->{$column} !== $tenantId) {
                abort(403, 'This record belongs to another business.');
            }
        });

        static::creating(function (Model $model) {
            $tenantId = TenantContext::id();
            $column = static::tenantColumn();
            if ($tenantId !== null && $model->{$column} === null) {
                $model->{$column} = $tenantId;
            }
        });
    }

    public static function tenantColumn(): string
    {
        return 'business_id';
    }

    /** Query across all businesses (platform admin / maintenance code only). */
    public static function withoutTenantScope(): Builder
    {
        return static::withoutGlobalScope('tenant');
    }
}
