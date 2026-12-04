<?php

namespace App\Repository\Eloquent;


use App\Constants\PermissionActions;
use App\Constants\PermissionsConstants;
use App\Constants\PermissionServices;
use App\Constants\RolesConstants;
use App\Constants\UserTypes;
use App\Services\BusinessAccess;
use App\Models\Business;
use App\Models\User;
use App\Repository\PermissionRepositoryInterface;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class PermissionRepository extends BaseRepository implements PermissionRepositoryInterface
{

    public function __construct(Permission $model)
    {
        parent::__construct($model);
    }

    /**
     * @param $userId : id for the user
     * @param $businessName : like PermissionsConstants::Business
     * @param $role : like RolesConstants::OWNER
     * @param $businessId : int
     */
    public function setPermission($userId, $businessName, $role, $businessId)
    {
        $user = User::find($userId);
        $permissionName = $this->getPermissionName($businessName, $role, $businessId);
        $myWebPermission = Permission::findOrCreate($permissionName, 'web');
        $user->givePermissionTo([$myWebPermission]);
    }

    /**
     * @param $businessName : like PermissionsConstants::Business
     * @param $role : like RolesConstants::OWNER
     * @param $id : int
     * @return string
     */
    public function getPermissionName($businessName, $role, $id): string
    {
        return $businessName . '.' . $role . '.' . $id;
    }

    /**
     * What each QR-login sub-user type may do on its branch.
     * They used to get the bare `branch.{id}` permission, which with wildcard permissions
     * enabled means every action on the branch (users, settings, permissions, ...).
     */
    public const SUB_USER_PERMISSIONS = [
        UserTypes::SUPERVISOR => [
            'orders.*', 'reservations.*', 'invoices.*',
            'users.read', 'users.create', 'users.update',
            'items.read', 'holidays.read', 'areas.read', 'seats.read', 'services.read',
            'statistics.read', 'coupouns.read',
        ],
        UserTypes::CASHIER => ['orders.*', 'invoices.*', 'reservations.read', 'items.read', 'users.read', 'users.create'],
        UserTypes::KITCHEN => ['orders.read', 'orders.update', 'items.read'],
        UserTypes::DRIVER => ['orders.read', 'orders.update'],
    ];

    /** Explicit branch permission names for a sub-user type (`orders.*` expanded to each action). */
    public static function subUserPermissionNames($branchId, string $type): array
    {
        $names = [];
        foreach (self::SUB_USER_PERMISSIONS[$type] ?? [] as $entry) {
            [$service, $action] = explode('.', $entry);
            $actions = $action === '*' ? array_values(PermissionActions::getConstants()) : [$action];
            foreach ($actions as $a) {
                $names[] = PermissionsConstants::Branch . ".$branchId.$service.$a";
            }
        }
        return $names;
    }

    /** Give a sub-user exactly its type's permissions on the branch (replacing any it had). */
    public function grantSubUserPermissions($branchId, User $user, string $type): void
    {
        $names = self::subUserPermissionNames($branchId, $type);
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $user->syncPermissions($names);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function createBranchPermission($branchId, $assignUser = null)
    {
        $permissionName = PermissionsConstants::Branch . '.' . $branchId;
        Permission::findOrCreate($permissionName, 'web');
        if ($assignUser)
            $assignUser->givePermissionTo($permissionName);
    }


    public function createBranchServicePermissions($branchId)
    {
        $permissionsToCreate = [];
        foreach (PermissionServices::getConstants() as $service) {
            foreach (PermissionActions::getConstants() as $action) {
                $permissionName = 'branch.' . $branchId . '.' . $service . '.' . $action;
                $permissionsToCreate[] = [
                    'name' => $permissionName,
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now()
                ];
            }
        }
        if (!empty($permissionsToCreate)) {
            Permission::insert($permissionsToCreate);
        }
    }

    public function createBusinessPermission($businessId, $assignUser = null)
    {
        $permissionName = PermissionsConstants::Business . '.' . $businessId;
        Permission::findOrCreate($permissionName, 'web');
        if ($assignUser)
            $assignUser->givePermissionTo($permissionName);
    }

    public function getUserPermissions($branchId, $userId)
    {
        $user = User::find($userId);
        $control = $user->control;
        $dashboard_access = $user->dashboard_access;
        $permissions = $user->getAllPermissions()
            ->filter(function ($permission) use ($branchId) {
                return str_starts_with($permission->name, "branch.$branchId.");
            })
            ->pluck('name');
        return compact('permissions', 'control', 'dashboard_access');
    }

    /**
     * Set control data
     * "control": [{
     *      "branch_ids": [ "2" , "5"],
     *      "business_id": "2"
     * }],
     * @return void
     */
    public function setControlData($branchId, $user)
    {
        $controlData = $user->control;
        $businessId = request()->route('businessId') ?? request('businessId');
        $isFound = false;
        if (is_array($controlData)) {
            foreach ($controlData as &$control) {
                if (intval($control['business_id']) === intval($businessId)) {
                    $branchIds = $control['branch_ids'];
                    if (is_array($branchIds)) {
                        $branchIds[] = $branchId;
                        $control['branch_ids'] = array_unique($branchIds);
                    } else {
                        $control['branch_ids'] = [$branchId];
                    }
                    $isFound = true;
                }
            }
        }
        if (!$isFound) {
            $controlData[] = [
                'business_id' => $businessId ,
                'branch_ids' => [$branchId]
            ];
        }
        $user->update(['control' => $controlData]);
        $user->assignRole(RolesConstants::BRANCH_MANAGER);
    }

    public function setUserPermissions($branchId, $userId, $permissions, $applyAll = false)
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $user = User::find($userId);
        $businessId = (int)request()->route('businessId');

        if(!$applyAll){
            if (!BusinessAccess::isAdmin(auth('sanctum')->user()) &&
                !BusinessAccess::isOwner(auth('sanctum')->user(), $businessId)) {
                abort(403, "Not permitted");
            }
        }

        $actions = PermissionActions::getConstants();
        $services = PermissionServices::getConstants();

        $dashboardAccess = request()->get('dashboard_access', false);
        $newPermissions = [];
        if (!$dashboardAccess) {
            // reset permissions as all services permissions will be revoked
            $permissions = [];
            $user->update(['control' => null]);
        } else {
            // please don't put as the user will take all permissions with wildcard config
            // Permission::findOrCreate(PermissionsConstants::Branch . '.' . $branchId, 'web');
            $this->setControlData($branchId, $user);
        }

        // create permissions for branch if not exist'
        $premSlug = PermissionsConstants::Branch.".".$branchId;
        $existingPermissions = Permission::where('name','like',"$premSlug%")->pluck('name')->toArray();
        $permissionsToCreate = [];

        foreach ($services as $service) {
            foreach ($actions as $action) {
                $prem = PermissionsConstants::Branch.".$branchId.$service.$action";
                if (!in_array($prem, $existingPermissions)) {
                    $permissionsToCreate[] = ['name' => $prem, 'guard_name' => 'web'];
                }
                if ($applyAll || in_array("$service.$action", $permissions)) {
                    $newPermissions[] = $prem;
                }
            }
        }
        // Bulk insert (faster)
        Permission::insert($permissionsToCreate);

        foreach ($services as $service) {
            foreach ($actions as $action) {
                $prem = PermissionsConstants::Branch.".$branchId.$service.$action";
                if($applyAll) {
                    $newPermissions[] = $prem;
                } else if (in_array("$service.$action", $permissions)) {
                    $newPermissions[] = $prem;
                }
            }
        }
        $user->syncPermissions($newPermissions);
        $user->update(['dashboard_access' => $dashboardAccess]);
        return $this->getUserPermissions($branchId, $userId);
    }
}
