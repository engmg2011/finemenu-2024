<?php

namespace App\Services;

use App\Constants\PermissionsConstants;
use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\User;

/**
 * Cross-business access checks.
 * "admin" is treated as a platform-wide role.
 */
class BusinessAccess
{
    public static function isAdmin(?User $user): bool
    {
        return $user !== null && $user->hasRole(RolesConstants::ADMIN);
    }

    public static function isOwner(?User $user, $businessId): bool
    {
        if (!$user || !$businessId) return false;
        $ownerId = Business::whereKey($businessId)->value('user_id');
        return $ownerId !== null && (int) $ownerId === (int) $user->id;
    }

    public static function branchInBusiness($branchId, $businessId): bool
    {
        return $branchId && $businessId
            && Branch::whereKey($branchId)->where('business_id', $businessId)->exists();
    }

    /** Abort with 404 when the branch is not part of the business. */
    public static function assertBranchInBusiness($branchId, $businessId): void
    {
        if (!self::branchInBusiness($branchId, $businessId)) {
            abort(404, 'Branch not found');
        }
    }

    /** The user's home business is this business. */
    public static function userInBusiness(?User $target, $businessId): bool
    {
        return $target !== null && $businessId
            && $target->business_id !== null
            && (int) $target->business_id === (int) $businessId;
    }

    /** The user is staff of this business through the permissions "control" data. */
    public static function userControlsBusiness(?User $target, $businessId): bool
    {
        if (!$target || !is_array($target->control)) return false;
        foreach ($target->control as $control) {
            if ((int) ($control['business_id'] ?? 0) === (int) $businessId) return true;
        }
        return false;
    }

    /**
     * Admin, the business owner, or a user holding branch.{id}.{service}.{action}
     * on the given branch (or on any branch of the business when $branchId is null).
     */
    public static function can(User $user, $businessId, string $service, string $action, $branchId = null): bool
    {
        if (self::isAdmin($user) || self::isOwner($user, $businessId)) return true;
        $branchIds = $branchId !== null
            ? [$branchId]
            : Branch::where('business_id', $businessId)->pluck('id')->all();
        foreach ($branchIds as $id) {
            if ($user->checkPermissionTo(PermissionsConstants::Branch . ".$id.$service.$action")) {
                return true;
            }
        }
        return false;
    }

    /**
     * Integer value of the `{param}` directly after `/$segment/` in the route URI, or null.
     * Non-numeric values (e.g. a branch slug) are ignored.
     */
    public static function routeParamAfter(\Illuminate\Routing\Route $route, string $segment): ?int
    {
        if (!preg_match('#(?:^|/)' . preg_quote($segment, '#') . '/\{(\w+)\??\}#', $route->uri(), $m)) {
            return null;
        }
        $value = $route->parameter($m[1]);
        return ($value === null || !ctype_digit((string) $value)) ? null : (int) $value;
    }

    /** Business a model belongs to (Business, Branch, Category, Item, Menu, User, ...), or null. */
    public static function businessIdOf($model): ?int
    {
        return \App\Models\Media::businessIdOf($model);
    }

    /** The user is the platform admin, or the owner of / holds an owner role in the target's business. */
    public static function isPrivilegedAccount(User $target): bool
    {
        if (self::isAdmin($target) || $target->hasRole(RolesConstants::BUSINESS_OWNER)) return true;
        return $target->business_id !== null && self::isOwner($target, $target->business_id);
    }
}
