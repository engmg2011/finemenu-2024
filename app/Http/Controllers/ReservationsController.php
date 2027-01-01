<?php

namespace App\Http\Controllers;

use App\Constants\BusinessTypes;
use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Http\Resources\DataResource;
use App\Models\Business;
use App\Models\Reservation;
use App\Repository\ReservationRepositoryInterface;
use App\Services\BusinessAccess;
use App\Services\HotelBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReservationsController extends Controller
{

    public function __construct(protected ReservationRepositoryInterface $repository)
    {
    }

    public function index()
    {
        $branchId = request()->route('branchId');
        $businessId = request()->route('businessId');
        $user = auth('sanctum')->user();
        checkUserPermission($user, $branchId,
            PermissionServices::Reservations, PermissionActions::Read);
        $list = $this->repository->listModel($businessId, $branchId);
        return DataResource::collection($list);
    }

    public function filter(Request $request)
    {
        $user = auth('sanctum')->user();
        $branchId = request()->route('branchId');
        checkUserPermission($user, $branchId,
            PermissionServices::Reservations, PermissionActions::Read);
        $ordersList = $this->repository->filter($request);
        return DataResource::collection($ordersList);
    }

    public function filterWebApp(Request $request)
    {
        $ordersList = $this->repository->filter($request);
        return DataResource::collection($ordersList);
    }

    public function isAvailable(Request $request)
    {
        $branchId = request()->route('branchId');
        $businessId = request()->route('businessId');

        $request->validate([
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ]);
        $data = $request->all();
        $business = Business::findOrFail($businessId);
        if ($business->type === BusinessTypes::HOTEL) {
            if (!app(HotelBookingService::class)->isFree($data, $business, $branchId))
                abort(400, "Not available, please choose different dates or try again later");
            return \response()->json(true);
        }
        $this->repository->checkAllowedReservationUnits($data, $businessId, $branchId);
        return \response()->json(true);
    }

    public function userReservations()
    {
        $branchId = request()->route('branchId');
        $businessId = request()->route('businessId');
        $conditions = [['reserved_for_id' => auth('sanctum')->id()]];
        return DataResource::collection($this->repository->listModel($businessId, $branchId, $conditions));
    }

    public function show()
    {
        $id = \request()->route('id');
        $businessId = request()->route('businessId');
        $branchId = request()->route('branchId');
        if (!BusinessAccess::can(auth('sanctum')->user(), $businessId,
            PermissionServices::Reservations, PermissionActions::Read, $branchId))
            abort(403, "You don't have permission");
        if (!Reservation::where(['business_id' => $businessId, 'branch_id' => $branchId])->whereKey($id)->exists())
            abort(404, 'Reservation not found');
        return \response()->json($this->repository->get($id));
    }

    public function showForReservationOwner()
    {
        // Route params are passed by position, so a `$id` argument received the businessId
        $id = request()->route('id');
        $model = Reservation::find($id);
        if (!$model || (int) $model->reserved_for_id !== (int) auth('sanctum')->id()) {
            abort(404, 'Reservation not found');
        }
        return \response()->json($this->repository->get($id));
    }

    private function prepareData(&$data)
    {
        $data['branch_id'] = request()->route('branchId');
        $data['business_id'] = request()->route('businessId');
        $user = auth('sanctum')->user();

        checkUserPermission($user, $data['branch_id'],
            PermissionServices::Reservations, PermissionActions::Create);
        if (isset($data['invoices']))
            checkUserPermission($user, $data['branch_id'],
                PermissionServices::Invoices, PermissionActions::Create);

        if(isset($data['from']) && isset($data['to'])) {
            $business = Business::find($data['business_id']);
            $data['from'] = businessToUtcConverter($data['from'], $business);
            $data['to'] = businessToUtcConverter($data['to'], $business);
        }
    }

    public function create(Request $request)
    {
        $data = $request->all();
        $this->prepareData($data);
        return \response()->json($this->repository->create($data));
    }


    public function branchList($businessId)
    {
        $branchId = \request()->route('branchId');
        return DataResource::collection($this->repository->list([["branch_id" => $branchId]]));
    }


    /**
     * Update the specified resource in storage.
     *
     * @param Request $request
     * @param int $id
     * @return JsonResponse
     */
    public function update(Request $request)
    {
        $id = \request()->route('id');
        $data = $request->all();
        $this->prepareData($data);
        return \response()->json($this->repository->updateModel($id, $data));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param int $id
     * @return Response
     */
    public function destroy($id)
    {
        //
        $user = auth('sanctum')->user();
        checkUserPermission($user, \request()->route('branchId'),
            PermissionServices::Reservations, PermissionActions::Delete);
    }


    public function filterReservables(Request $request){
        $request->validate([
            'from' => 'required|date',
            'to' => 'required|date',
        ]);
        $data = $request->all();
        return response()->json($this->repository->filterReservables($data));
    }
}
