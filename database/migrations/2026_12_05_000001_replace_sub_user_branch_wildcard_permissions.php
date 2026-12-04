<?php

use App\Constants\PermissionsConstants;
use App\Constants\UserTypes;
use App\Models\User;
use App\Repository\Eloquent\PermissionRepository;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * QR-login sub-users (roles supervisor / cashier / kitchen / driver) were given the bare
 * `branch.{id}` permission. With wildcard permissions enabled that is every action on the
 * branch, including users, settings and permissions. Replace it with the explicit set for
 * their type (PermissionRepository::SUB_USER_PERMISSIONS). Other users are not touched.
 */
return new class extends Migration {
    /** Highest first: a user with several sub-user roles gets the widest set. */
    private const TYPES = [UserTypes::SUPERVISOR, UserTypes::CASHIER, UserTypes::KITCHEN, UserTypes::DRIVER];

    private function subUsers()
    {
        return User::whereHas('roles', fn($q) => $q->whereIn('name', self::TYPES))->with('roles', 'permissions');
    }

    private function typeOf(User $user): string
    {
        $roles = $user->roles->pluck('name')->all();
        foreach (self::TYPES as $type) {
            if (in_array($type, $roles, true)) return $type;
        }
        return UserTypes::DRIVER;
    }

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $converted = 0;
        $this->subUsers()->chunkById(200, function ($users) use (&$converted) {
            foreach ($users as $user) {
                $bare = $user->permissions->pluck('name')
                    ->filter(fn($name) => preg_match('/^' . PermissionsConstants::Branch . '\.\d+$/', $name));
                if ($bare->isEmpty()) continue;
                $type = $this->typeOf($user);
                foreach ($bare as $name) {
                    $branchId = (int) substr($name, strlen(PermissionsConstants::Branch) + 1);
                    foreach (PermissionRepository::subUserPermissionNames($branchId, $type) as $explicit) {
                        Permission::findOrCreate($explicit, 'web');
                        $user->givePermissionTo($explicit);
                    }
                    $user->revokePermissionTo($name);
                }
                $converted++;
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Log::info("Sub-user permissions: replaced branch wildcard for $converted users");
    }

    public function down(): void
    {
        // Give back the bare branch permission for every branch a sub-user has explicit permissions on
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->subUsers()->chunkById(200, function ($users) {
            foreach ($users as $user) {
                $branchIds = $user->permissions->pluck('name')
                    ->map(fn($name) => preg_match('/^' . PermissionsConstants::Branch . '\.(\d+)\./', $name, $m) ? $m[1] : null)
                    ->filter()->unique();
                foreach ($branchIds as $branchId) {
                    $bare = PermissionsConstants::Branch . ".$branchId";
                    Permission::findOrCreate($bare, 'web');
                    $user->givePermissionTo($bare);
                    $user->revokePermissionTo(PermissionRepository::subUserPermissionNames($branchId, $this->typeOf($user)));
                }
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
