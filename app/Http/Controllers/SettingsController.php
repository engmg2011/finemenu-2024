<?php

namespace App\Http\Controllers;

use App\Constants\CategoryTypes;
use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Http\Resources\DataResource;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use App\Services\BusinessAccess;
use App\Repository\SettingRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Exception;

class SettingsController extends Controller
{
    public function __construct(private SettingRepositoryInterface $repository)
    {
    }

    /** Models settings can belong to. The class comes from SetRequestModel, never trust others. */
    private const SETTABLE_MODELS = [Business::class, Branch::class, Category::class, Item::class, User::class];

    /**
     * Load the settings owner and check the current user may read or change its settings.
     */
    private function settableModel(Request $request, $modelId, bool $write)
    {
        $modelName = $request->get('model');
        if (!in_array($modelName, self::SETTABLE_MODELS, true))
            abort(400, "no data found");
        $model = $modelName::find($modelId);
        if (!$model)
            abort(400, "no data found");

        $user = auth('sanctum')->user();

        // User settings: only the user themselves (or a platform admin)
        if ($model instanceof User) {
            if (!$user || ((int) $user->id !== (int) $model->id && !BusinessAccess::isAdmin($user)))
                abort(404, "no data found");
            return $model;
        }

        $businessId = BusinessAccess::businessIdOf($model);

        // Platform-level feature categories: readable by anyone, changed by admins only
        if ($model instanceof Category && $businessId === null && $model->type === CategoryTypes::FEATURES) {
            if ($write && !BusinessAccess::isAdmin($user))
                abort(403, "You don't have permission to change these settings");
            return $model;
        }

        if (!$user)
            abort(404, "no data found");
        if (BusinessAccess::isAdmin($user))
            return $model;
        if ($businessId === null || $businessId !== (int) $user->business_id)
            abort(404, "no data found");
        if ($write) {
            $branchId = $model instanceof Branch ? $model->id : null;
            if (!BusinessAccess::can($user, $businessId, PermissionServices::Settings, PermissionActions::Update, $branchId))
                abort(403, "You don't have permission to change these settings");
        }
        return $model;
    }

    private function adminOnly(): void
    {
        if (!BusinessAccess::isAdmin(auth('sanctum')->user()))
            abort(403, "you don't have permission to access this resource");
    }

    /**
     * Display a listing of the resource.
     *
     * @return AnonymousResourceCollection
     */
    public function index()
    {
        $this->adminOnly();
        return DataResource::collection($this->repository->list());
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function createSetting(Request $request): JsonResponse
    {
        // By name: positional route args gave this the businessId on business/{businessId}/items/{modelId}/...
        $modelId = $request->route('modelId');
        $model = $this->settableModel($request, $modelId, true);
        return \response()->json($this->repository->createSetting($model, $request->all()));
    }

    public function setSetting(Request $request): JsonResponse
    {
        $modelId = $request->route('modelId');
        $model = $this->settableModel($request, $modelId, true);
        return \response()->json(
            $this->repository->setSettings($model, $request->all())
        );
    }

    /**
     * @param Request $request
     * @param $modelId
     * @return JsonResponse
     */
    public function listSettings(Request $request): JsonResponse
    {
        $modelId = $request->route('modelId');
        $model = $this->settableModel($request, $modelId, false);
        return \response()->json($this->repository->listSettings($model));
    }

    /**
     * Display the specified resource.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function show($id): JsonResponse
    {
        $this->adminOnly();
        return \response()->json($this->repository->find($id));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param Request $request
     * @param int $id
     * @return JsonResponse
     */
    public function updateSetting(Request $request)
    {
        $modelId = $request->route('modelId');
        $settingId = $request->route('settingId');
        $model = $this->settableModel($request, $modelId, true);
        $request->request->add(['id' => $settingId]);
        return \response()->json($this->repository->updateSetting($model, $request->all()));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param int $id
     */
    public function destroy($id)
    {
        $this->adminOnly();
        return \response()->json($this->repository->delete($id));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param Request $request
     * @param $modelId
     * @param $settingId
     * @return JsonResponse
     */
    public function deleteSetting(): JsonResponse
    {
        $modelId = \request()->route('modelId');
        $settingId = \request()->route('settingId');
        $relationModel = $this->settableModel(\request(), $modelId, true);
        \request()->request->add(['id' => $settingId]);
        return \response()->json($this->repository->deleteSetting($relationModel, \request()->all()));
    }
}
