<?php

namespace App\Http\Controllers;

use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Models\User;
use App\Repository\PermissionRepositoryInterface;
use App\Services\BusinessAccess;

class PermissionsController extends Controller
{
    public function __construct(private PermissionRepositoryInterface $permissionRepository)
    {
    }

    public function services(){
        return response()->json(PermissionServices::getConstants());
    }

    public function actions(){
        return response()->json(PermissionActions::getConstants());
    }

    /**
     * The branch must belong to the business in the URL, and the target user must be
     * part of that business (home business, or already staff through control data).
     * Without this, an owner could grant themselves another business's branch permissions.
     */
    private function assertScope($branchId, $userId): User
    {
        $businessId = request()->route('businessId');
        BusinessAccess::assertBranchInBusiness($branchId, $businessId);
        $target = User::find($userId);
        if (!$target || (!BusinessAccess::userInBusiness($target, $businessId)
                && !BusinessAccess::userControlsBusiness($target, $businessId))) {
            abort(404, 'User not found');
        }
        return $target;
    }

    public function getUserPermissions()
    {
        $branchId = request()->route('branchId');
        $userId = request()->route('userId');
        $this->assertScope($branchId, $userId);
        return response()->json($this->permissionRepository->getUserPermissions($branchId, $userId));
    }

    public function setUserPermissions()
    {
        $branchId = request()->route('branchId');
        $userId = request()->route('userId');
        $this->assertScope($branchId, $userId);
        $permissions= request('permissions');

        return response()->json($this->permissionRepository->setUserPermissions($branchId, $userId, $permissions));
    }
}
