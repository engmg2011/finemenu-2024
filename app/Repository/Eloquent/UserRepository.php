<?php

namespace App\Repository\Eloquent;


use App\Constants\UserTypes;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Device;
use App\Models\LoginSession;
use App\Models\User;
use App\Repository\UserRepositoryInterface;
use App\Services\BusinessAccess;
use App\Services\QrService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;


class UserRepository extends BaseRepository implements UserRepositoryInterface
{
    const LoginUserRelations = ['business.locales',
        'business.media',
        'business.branches.locales',
        'business.branches.media',
        'settings', 'contacts'];

    public function __construct(User                                  $model,
                                private readonly PermissionRepository $permissionRepository)
    {
        parent::__construct($model);
    }

    public function processUser(array $data)
    {
        if (isset($data['is_employee']))
            $data['is_employee'] = filter_var($data['is_employee'], FILTER_VALIDATE_BOOLEAN);

        return array_only($data, ['name', 'email', 'phone', 'currency',
            'password', 'email_verified_at', 'phone_verified_at',
            'business_id', 'dashboard_access', 'is_employee',
            'registration_source', 'created_by_user_id', 'civil_id']);
    }

    public function createModel(array $data)
    {
        if ($data['password'])
            $data['password'] = bcrypt($data['password']);
        return $this->model->create($this->processUser($data));
    }

    public function search($businessId, array $data)
    {
        return User::whereNull('deleted_at')
            ->where(function ($query) use ($businessId) {
                return $query->where('business_id', $businessId)
                    ->orWhereHas('business', function ($query) use ($businessId) {
                        $query->where('id', $businessId);
                    });
            })
            ->where(function ($query) use ($data) {
                return $query->where('name', 'like', "%{$data['search']}%")
                    ->orWhere('email', 'like', "%{$data['search']}%")
                    ->orWhere('phone', 'like', "%{$data['search']}%");
            })
            ->where(function ($query) use ($data) {
                $isEmployee = filter_var($data['isEmployee'] ?? false , FILTER_VALIDATE_BOOLEAN);
                if($isEmployee){
                    return $query->where('is_employee', $isEmployee);
                }
            })
            ->paginate(5);
    }


    public function menu($user_id)
    {
        return User::with([
            'categories.locales', 'categories.media', 'categories.children.locales',
            'categories.children.media', 'categories.items.locales', 'categories.items.media', 'categories.items.prices.locales',
            'categories.children.items.locales', 'categories.children.items.media', 'categories.children.items.prices.locales',
            'items.locales', 'items.media', 'items.prices.locales'
        ])->find($user_id);
    }

    /**
     * @return mixed
     */
    public function list()
    {
        return User::orderByDesc('id')->whereNull('deleted_at')->paginate(request('per-page', 15));
    }

    public function listModel()
    {
        // TODO :: assign employees to some branches
        $businessId = request()->route('businessId');
        $isEmployee = filter_var(request('isEmployee', false), FILTER_VALIDATE_BOOLEAN);

        return $this->buildUserListQuery($businessId, $isEmployee);
    }

    public function listEmployees()
    {
        // TODO :: assign employees to some branches
        $businessId = request()->route('businessId');
        $isEmployee = true;

        return $this->buildUserListQuery($businessId, $isEmployee, true);;
    }

    private function buildUserListQuery(string $businessId, bool $isEmployee, $formatData = false)
    {
        $userId = request('id', null);
        $sortBy = request('sortBy', 'id');
        $sortType = request('sortType', 'desc');
        $name = request('name', null);
        $email = request('email', null);
        $phone = request('phone', null);
        $withSettings = filter_var(request('settings', false), FILTER_VALIDATE_BOOLEAN);

        $query = $this->model->query();

        if ($userId)
            $query->where('id', $userId);
        if ($name)
            $query->where('name', 'like', "%{$name}%");
        if ($email)
            $query->where('email', 'like', "%{$email}%");
        if ($phone)
            $query->where('phone', 'like', "%{$phone}%");
        if ($withSettings)
            $query->with('settings');

        $query->where(fn($q) => $isEmployee ? $q->where('is_employee', $isEmployee) : $q);

        if ($formatData)
            $query->select('id', 'name', 'profile_photo_path')
                ->with('settings', function ($query) {
                    $query->where('key', 'shifts');
                });
        else if ($withSettings)
            $query->with('settings');
        return $query->where('business_id', $businessId)->whereNull('deleted_at')
            ->orderBy($sortBy, $sortType)
            ->paginate(request('per-page', 15));
    }

    public function get(int $id)
    {
        return $this->model->with('contacts')->find($id);
    }

    public function updateModel($id, array $data): \Illuminate\Database\Eloquent\Builder|array|\Illuminate\Database\Eloquent\Collection|\Illuminate\Database\Eloquent\Model
    {
        if (isset($data['password']) && $data['password'] !== "")
            $data['password'] = bcrypt($data['password']);
        else
            unset($data['password']);

        $model = tap($this->model->findOrFail($id))
            ->update($this->processUser($data));
        return User::with('media')->find($model->id);
    }


    /** Roles a device can get by scanning a login QR */
    const LOGIN_QR_TYPES = [UserTypes::KITCHEN, UserTypes::CASHIER, UserTypes::DRIVER, UserTypes::SUPERVISOR];

    public function createLoginQr($businessId, $branchId, string $type = UserTypes::SUPERVISOR)
    {
        $token = bin2hex(random_bytes(16));

        LoginSession::create([
            'login_session' => $token,
            'branch_id' => $branchId,
            'type' => $type,
            'valid_until' => Carbon::now()->toDateString(),
            'expires_at' => Carbon::now()->addMinutes(config('login_qr.ttl_minutes')),
        ]);

        // `type` is only there for old app versions; the login uses the stored one
        $content = route('login.qr', compact('token', 'branchId', 'type', 'businessId'));

        return (new QrService())->generateBase64QrCode($content);
    }

    public function generateRandomString($length = 10)
    {
        $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $charactersLength = strlen($characters);
        $randomString = '';
        for ($i = 0; $i < $length; $i++) {
            $randomString .= $characters[random_int(0, $charactersLength - 1)];
        }
        return $randomString;
    }

    public function getDomain()
    {
        $host = request()->getHost();
        $parts = explode('.', $host);
        return implode('.', array_slice($parts, -2));
    }

    public function getBranchSubUser($branchId, $userType): User
    {
        $branch = Branch::find($branchId);
        $userSlug = $branch->slug . '-' . $userType;
        $userEmail = $userSlug . '@' . $this->getDomain();
        for ($i = 0; $i < 100; $i++) {
            if (!User::where('email', $userEmail)->exists())
                break;
            $userEmail = $userSlug . '-' . rand(0, 100) . '@' . $this->getDomain();
        }
        $subUser = User::create(['email' => $userEmail,
            'name' => $userSlug,
            'type' => $userType,
            'password' => $this->generateRandomString(),
            'business_id' => $branch->business_id,
            'is_employee' => true,
        ]);
        $subUser->assignRole($userType);
        $this->permissionRepository->grantSubUserPermissions($branchId, $subUser, $userType);
        return $subUser;
    }

    /**
     * // Create a device for sub user
     * // if no device name sent : create device for this user and save device name
     * // if device name sent : unAuthorize the old device with the same device name
     * // save ip, last login, last sync, OS, ....
     * @param Request $request
     * @param $subUser
     * @param $token
     * @return Device
     */
    public function subUserDevice(Request $request, $subUser, $authToken, $branchSlug): Device
    {
        $branchId = \request()->route('branchId');

        $deviceName = $request->input('device_name');
        if (!$deviceName)
            $deviceName = $branchSlug . '-' . random_int(1000, 9999);

        // Matched by name *and* user: by name alone any login could take over another device row
        return Device::updateOrCreate(['device_name' => $deviceName, 'user_id' => $subUser->id], [
            'token_id' => $authToken->accessToken->id,
            'user_id' => $subUser->id,
            'branch_id' => $branchId,
            'type' => $subUser->type,
            'device_name' => $deviceName,
            'os' => request()->header('User-Agent'),
            'onesignal_token' => request()->input('onesignal_token'),
            'version' => request()->header('App-Version'),
            'info' => request()->header('App-Info'),
            'last_active' => Carbon::now()
        ]);

    }

    /**
     * // Create a device for a user
     * // if no device name sent : create device for this user and save device name
     * // if device name sent : unAuthorize the old device with the same device name
     * // save ip, last login, last sync, OS, ....
     * @param Request $request
     * @param $subUser
     * @param $token
     * @return Device
     */
    public function userDevice(Request $request, $user, $authToken): Device
    {
        $deviceName = $request->input('device_name');
        if (!$deviceName)
            $deviceName = strtolower(str_replace(' ', '_', $user->name)) . '-' . random_int(1000, 9999);

        // Matched by name *and* user: by name alone any login could take over another device row
        return Device::updateOrCreate(['device_name' => $deviceName, 'user_id' => $user->id], [
            'token_id' => $authToken->accessToken->id,
            'user_id' => $user->id,
            'device_name' => $deviceName,
            'os' => request()->header('User-Agent'),
            'onesignal_token' => request()->input('onesignal_token'),
            'version' => request()->header('App-Version'),
            'info' => request()->header('App-Info'),
            'last_active' => Carbon::now()
        ]);

    }

    public function loginByQr(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'device_name' => 'nullable|string',
        ]);

        if ($validator->fails())
            return response()->json(['message' => 'Invalid QR code'], 401);

        // In a transaction, so a login that fails half way doesn't use up the code
        return DB::transaction(function () use ($request) {
            $branch = Branch::where('business_id', $request->route('businessId'))
                ->find($request->route('branchId'));
            $type = $branch ? $this->useLoginSession($request->input('token'), $branch->id) : null;
            if (!$type)
                return response()->json(['message' => 'Invalid QR Login code'], 400);

            $subUser = $this->getBranchSubUser($branch->id, $type);
            $authToken = $subUser->createToken('QR Auth Token');
            $subUser['token'] = $authToken->plainTextToken;

            $business = Business::with('locales', 'media', 'branches.locales', 'branches.media')->find($branch->business_id);

            $device = $this->subUserDevice($request, $subUser, $authToken, $branch->slug);
            return response()->json(compact('device', 'business') + [
                    'user' => $subUser,
                    'branch_slug' => $branch->slug,
                    'message' => 'Logged in successfully',
                ]);
        });
    }

    /**
     * Use up a login QR code. Returns the role it gives, or null when the code is unknown,
     * expired, already used or made for another branch.
     */
    private function useLoginSession(string $token, int $branchId): ?string
    {
        // One UPDATE, so two devices scanning at the same moment can't both use the code
        $used = LoginSession::where('login_session', $token)
            ->where('branch_id', $branchId)
            ->whereIn('type', self::LOGIN_QR_TYPES)
            ->where('expires_at', '>', Carbon::now())
            ->whereNull('used_at')
            ->update(['used_at' => Carbon::now()]);

        return $used ? LoginSession::where('login_session', $token)->value('type') : null;
    }

    /**
     * The user can delete his own account or the owner | Supervisor | Admin can delete any account
     * @param $id
     */
    public function destroy($id)
    {
        $id = intval($id);
        $authUser = User::find(auth()->user()->id);
        $user = User::find($id);
        if ($authUser->id === $id) {
            $user->deleted_at = Carbon::now();
            $user->save();
            return ["message" => "User deleted successfully"];
        }
        $businessId = $user->business_id;
        if ($businessId) {
            if ($authUser->hasAnyRole(UserTypes::SUPERVISOR, UserTypes::ADMIN, UserTypes::OWNER) ||
            Business::find($businessId)->user_id === $authUser->id) {
                $controlData = $authUser->control;
                if (is_array($controlData)) {
                    foreach ($controlData as &$control) {
                        if (intval($control['business_id']) === intval($businessId)) {
                            $user = $this->model->findOrFail($id);
                            $user->deleted_at = Carbon::now();
                            $user->save();
                            return ["message" => "User deleted successfully"];
                        }
                    }
                }
            }
        }
        abort(400, "You don't have permission to delete this user");
    }


}
