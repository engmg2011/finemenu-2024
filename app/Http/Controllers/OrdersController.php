<?php

namespace App\Http\Controllers;

use App\Constants\PermissionActions;
use App\Constants\PermissionsConstants;
use App\Constants\PermissionServices;
use App\Constants\RolesConstants;
use App\Http\Resources\DataResource;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Order;
use App\Repository\OrderRepositoryInterface;
use App\Services\BusinessAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class OrdersController extends Controller
{

    public function __construct(protected OrderRepositoryInterface $orderRepository)
    {
    }


    public function index()
    {
        $ordersList = match (\request()->get('for')) {
            RolesConstants::DRIVER => $this->orderRepository->driverOrders(),
            RolesConstants::CASHIER => $this->orderRepository->cashierOrders(),
            default => $this->orderRepository->list(),
        };
        return DataResource::collection($ordersList);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function create(Request $request)
    {
        // todo:: check if not exceeds BusinessSettings['EnableReservationsTill'] using getBusinessSettingByKey('EnableReservationsTill')
        $data = $request->all();
        $data['business_id'] = request()->route('businessId');
        $data['branch_id'] = request()->route('branchId');
        $business = Business::find($data['business_id']);
        if (!$this->canManageOrders($data['branch_id']))
            unset($data['prices'], $data['discounts'], $data['addons'], $data['locales'], $data['paid'], $data['status']);
        if (isset($data['order_lines']) && is_array($data['order_lines'])) {
            for ($i = 0; $i < count($data['order_lines']); $i++) {
                if (isset($data['order_lines'][$i]['reservation'])) {
                    $data['order_lines'][$i]['reservation']['from'] =
                        businessToUtcConverter($data['order_lines'][$i]['reservation']['from'], $business);
                    $data['order_lines'][$i]['reservation']['to'] =
                        businessToUtcConverter($data['order_lines'][$i]['reservation']['to'], $business);
                }
            }
        }
        return \response()->json($this->orderRepository->create($data, $business));
    }

    /** Only staff of the branch may set the order's prices, discounts, addons, locales, paid and status; the route alone doesn't prove it. */
    private function canManageOrders($branchId): bool
    {
        $branch = Branch::find($branchId);
        return $branch && auth('sanctum')->user()->hasAnyPermission([
                PermissionsConstants::Business . '.' . $branch->business_id,
                PermissionsConstants::Branch . '.' . $branch->id,
                PermissionsConstants::Branch . '.' . $branch->id . '.' . PermissionServices::Orders . '.' . PermissionActions::Create,
            ]);
    }

    /**
     * Display the specified resource.
     *
     * @param int $id
     * @return JsonResponse
     */
    /** orders.read on the URL branch (owner and admins always pass). */
    private function authorizeBranch(string $action = PermissionActions::Read): void
    {
        if (!BusinessAccess::can(auth('sanctum')->user(), request()->route('businessId'),
            PermissionServices::Orders, $action, request()->route('branchId')))
            abort(403, "You don't have permission");
    }

    public function show()
    {
        // Route params are passed by position, so a `$id` argument received the businessId
        $id = request()->route('id');
        $this->authorizeBranch();
        // Only orders of the URL branch (the middleware checked the branch is in the business)
        $exists = Order::where(['orderable_type' => Branch::class, 'orderable_id' => request()->route('branchId')])
            ->whereKey($id)->exists();
        if (!$exists)
            abort(404, 'Order not found');
        return \response()->json($this->orderRepository->get($id));
    }

    /**
     * Display the specified resource.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function showForCreator()
    {
        // Route params are passed by position, so a `$id` argument received the businessId
        $id = request()->route('id');
        $model = Order::find($id);
        if (!$model || (int) $model->user_id !== (int) auth('sanctum')->id()) {
            abort(404, 'Order not found');
        }
        return \response()->json($this->orderRepository->get($id));
    }

    /**
     * @param $businessId
     * @return AnonymousResourceCollection
     */
    public function branchOrders($businessId)
    {
        $this->authorizeBranch();
        $branchId = \request()->route('branchId');
        return DataResource::collection($this->orderRepository->branchOrders($branchId));
    }

    /**
     * @param $businessId
     * @return AnonymousResourceCollection
     */
    public function userOrders()
    {
        return DataResource::collection($this->orderRepository->userOrders());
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
        return \response()->json($this->orderRepository->update(\request()->route('id'), $request->all()));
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
    }
}
