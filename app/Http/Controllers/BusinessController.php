<?php

namespace App\Http\Controllers;

use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Http\Resources\DataResource;
use App\Repository\BusinessRepositoryInterface;
use App\Services\BusinessAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class BusinessController extends Controller
{
    public function __construct(private BusinessRepositoryInterface $repository)
    {
    }

    public function menu($businessId) {
        return response()->json($this->repository->getModel($businessId));
    }

    /**
     * Display a listing of the resource.
     *
     * @return AnonymousResourceCollection
     */
    public function index()
    {
        return DataResource::collection($this->repository->list());
    }

    /**
     * Display a listing of the resource.
     *
     * @return AnonymousResourceCollection
     */
    public function businessList()
    {
        return DataResource::collection($this->repository->businessList());
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function create(Request $request)
    {
        return \response()->json($this->repository->createModel($request->all()));
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return JsonResponse
     */
    public function show($id)
    {
        return \response()->json($this->repository->getModel($id));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param Request $request
     * @param  int  $id
     * @return JsonResponse
     */
    public function update(Request $request, $id)
    {
        if (!BusinessAccess::can(auth('sanctum')->user(), $id, PermissionServices::Business, PermissionActions::Update))
            abort(403, "You don't have permission to update this business");
        // Ownership is never changed through this endpoint. It used to set user_id to
        // whoever made the request, which handed the business to any editor.
        $data = $request->except(['user_id', 'creator_id']);
        return \response()->json($this->repository->updateModel($id, $data));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return JsonResponse
     */
    public function destroy($id)
    {
        return \response()->json($this->repository->destroy($id));
    }



}
