<?php

namespace App\Http\Controllers;

use App\Actions\DeviceAction;
use App\Http\Resources\DataResource;
use App\Models\Device;
use App\Services\BusinessAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use function response;

class DevicesController extends Controller
{
    private $action;

    public function __construct(DeviceAction $action)
    {
        $this->action = $action;
    }
    /**
     * Display a listing of the resource.
     *
     * @return AnonymousResourceCollection
     */
    /**
     * Devices hold the OneSignal push token, so each user sees and changes only their own
     * (platform admins: all). The api/devices routes used to expose every business's devices.
     */
    private function ownDevice(): Device
    {
        $user = auth('sanctum')->user();
        $query = Device::query();
        if (!BusinessAccess::isAdmin($user))
            $query->where('user_id', $user->id);
        $device = $query->find(request()->route('id'));
        if (!$device)
            abort(404, 'Device not found');
        return $device;
    }

    public function index()
    {
        $user = auth('sanctum')->user();
        if (BusinessAccess::isAdmin($user))
            return DataResource::collection($this->action->list());
        return DataResource::collection(
            Device::where('user_id', $user->id)->orderByDesc('id')->paginate(request('per-page', 15)));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function create(Request $request)
    {
        return response()->json($this->action->create($request->all()));
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return JsonResponse
     */
    public function show()
    {
        return response()->json($this->ownDevice());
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
        return response()->json($this->action->update($this->ownDevice()->id, $request->all()));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return JsonResponse
     */
    public function destroy()
    {
        return response()->json($this->action->destroy($this->ownDevice()->id));
    }
}
