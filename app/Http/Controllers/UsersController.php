<?php

namespace App\Http\Controllers;

use App\Constants\UserTypes;
use App\Enums\RegistrationSource;
use App\Http\Controllers\Auth\RegisterController;
use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Http\Resources\DataResource;
use App\Models\Category;
use App\Models\User;
use App\Repository\Eloquent\UserRepository;
use App\Repository\UserRepositoryInterface;
use App\Services\BusinessAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class UsersController extends Controller
{

    public function __construct(public UserRepositoryInterface $userRepository)
    {
    }

    /**
     * Display a listing of the resource.
     *
     * @return AnonymousResourceCollection
     */
    public function index()
    {
        return DataResource::collection($this->userRepository->listModel());
    }

    public function employees()
    {
        return DataResource::collection($this->userRepository->listEmployees());
    }

    /**
     * Show the form for creating a new resource.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function create(Request $request)
    {
        $data = $request->all();
        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'password' => 'required|confirmed|min:8',
            'email' => ['string', 'email', 'max:255', 'unique:users'],
            'phone' => ['string', 'min:8', 'max:15', 'unique:users'],
            'phone_required' => Rule::requiredIf(fn() => !isset($data['email']) && !isset($data['phone'])),
        ], [
            'phone_required' => "phone or email required"
        ]);
        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        $data['business_id'] = $request->route('businessId');
        $data['registration_source'] = RegistrationSource::ADMIN->value;
        $data['created_by_user_id'] = auth()->id();
        return \response()->json($this->userRepository->createModel($data));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function search(Request $request)
    {
        $businessId = request()->route('businessId');
        return \response()->json($this->userRepository->search($businessId, $request->all()));
    }

    /**
     * Display the specified resource.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function show()
    {
        $id = request()->route('userId');
        $businessId = request()->route('businessId');
        $authUser = auth('sanctum')->user();
        $target = User::find($id);
        // Only users of this business (or yourself) can be read through the business route
        if (!$target || ((int) $target->id !== (int) $authUser->id
                && !BusinessAccess::isAdmin($authUser)
                && !BusinessAccess::userInBusiness($target, $businessId))) {
            abort(404, 'User not found');
        }
        return \response()->json($this->userRepository->get($id));
    }

    /**
     * Fields a user may change on their own account.
     * business_id, dashboard_access, is_employee, *_verified_at, registration_source and
     * created_by_user_id are never taken from the request: changing business_id would move
     * the account into another business, and the verified flags would skip verification.
     */
    private const SELF_EDITABLE = ['name', 'email', 'phone', 'currency', 'password', 'civil_id'];
    private const MANAGER_EDITABLE = ['name', 'email', 'phone', 'currency', 'password', 'civil_id', 'is_employee'];

    /**
     * Who may update $target, and which fields. Aborts when not allowed.
     */
    private function editableFieldsFor(User $authUser, User $target, $businessId): array
    {
        if ((int) $authUser->id === (int) $target->id)
            return self::SELF_EDITABLE;

        if (BusinessAccess::isAdmin($authUser))
            return self::MANAGER_EDITABLE;

        // Another user: only from their own business route (the /users/{id} route is self-only)
        if (!$businessId || !BusinessAccess::userInBusiness($target, $businessId))
            abort(404, 'User not found');

        if (!BusinessAccess::can($authUser, $businessId, PermissionServices::Users, PermissionActions::Update))
            abort(403, "You don't have permission to update this user");

        // Only the business owner (or admin) can change the owner's or an admin's account
        if (BusinessAccess::isPrivilegedAccount($target) && !BusinessAccess::isOwner($authUser, $businessId))
            abort(403, "You don't have permission to update this user");

        return self::MANAGER_EDITABLE;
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
        $id = request()->route('modelId');
        $businessId = request()->route('businessId');
        $authUser = auth('sanctum')->user();
        $user = User::find($id);
        if (!$user)
            abort(404, 'User not found');
        $editable = $this->editableFieldsFor($authUser, $user, $businessId);

        $data = $request->all();

        // TODO :: Make apis to change password, email and phone
        if (isset($data['password']) && $data['password'] === "")
            unset($data['password']);

        $validator = Validator::make($data, [
            'email' => [
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($id),
            ],
            'phone' => [
                'string',
                'min:8',
                'max:15',
                Rule::unique('users', 'phone')->ignore($id),
            ],
            'name' => ['string', 'max:255'],
            'civil_id' => ['nullable', 'string', 'max:2048'],
            'password' => ['sometimes', 'string', 'confirmed', 'min:8'],
        ]);

        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        if (isset($data['photo']))
            $user->updateProfilePhoto($data['photo']);

        $data = array_only($request->all(), $editable);
        if (isset($data['password']) && $data['password'] === "")
            unset($data['password']);

        if(isset($data['phone']) && $data['phone'] !== $user->phone)
            $data['phone_verified_at'] = null;

        if(isset($data['email']) && $data['email'] !== $user->email)
            $data['email_verified_at'] = null;

        return \response()->json($this->userRepository->updateModel($id, $data));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function destroy($id)
    {
        return \response()->json($this->userRepository->destroy($id));
    }


    public function info(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        if (!$userId)
            return response()->json(['message' => 'Not authorized'], 401);

        $user = User::with([
            'media',
            'business.locales',
            'business.menus.locales',
            'business.branches.locales',
            'business.branches.areas.locales',
            'devices',
            'contacts'
        ])->find($userId);


        $user['token'] = $user->createToken('authToken')->plainTextToken;
        $user['is_admin'] = BusinessAccess::isAdmin($user); // UI only; admin routes check the role
        return response()->json($user);
    }

    /**
     * TODO :: should be removed after finishing new UI
     * @param $userId
     * @return JsonResponse
     */
    public function userItems($userId): JsonResponse
    {
        $categories = Category::where('user_id', $userId)
            ->with(['items.locales', 'items.media', 'items.prices.locales', 'items.addons', 'items.discounts'])
            ->orderBy('sort', 'asc')
            ->paginate(50);
        $items = [];
        foreach ($categories as $category) {
            foreach ($category->items as $item) {
                $items[] = $item;
            }
        }
        return \response()->json($items);
    }

    public function menu($businessId)
    {
        return response()->json($this->userRepository->menu($businessId));
    }


    public function createLoginQr()
    {
        $businessId = \request()->route('businessId');
        $branchId = \request()->route('branchId');
        BusinessAccess::assertBranchInBusiness($branchId, $businessId);
        // The QR logs a device in to the branch, so only people who
        // can create users on that branch may generate it.
        if (!BusinessAccess::can(auth('sanctum')->user(), $businessId,
            PermissionServices::Users, PermissionActions::Create, $branchId))
            abort(403, "You don't have permission to create a login QR for this branch");

        $data = request()->validate(['type' => ['nullable', Rule::in(UserRepository::LOGIN_QR_TYPES)]]);
        return $this->userRepository->createLoginQr($businessId, $branchId,
            $data['type'] ?? UserTypes::SUPERVISOR);
    }

    /**
     * GET on the URL inside the QR. A phone camera opens it in a browser, which must never log in:
     * it gets a page saying to use the app. App versions before the POST login still log in here.
     */
    public function openLoginQr(Request $request)
    {
        // Browsers ask for text/html when opening a link; requests made by an app don't
        $isPageVisit = $request->isMethod('HEAD')
            || str_contains((string) $request->header('Accept'), 'text/html');

        if ($isPageVisit)
            return response()->view('login-qr')->withHeaders([
                'Cache-Control' => 'no-store',
                'Vary' => 'Accept',
                'Referrer-Policy' => 'no-referrer',
            ]);

        if (!config('login_qr.allow_get_login'))
            return response()->json(['message' => 'Please update the app to log in'], 405, ['Allow' => 'POST']);

        return $this->loginByQr($request);
    }

    public function loginByQr(Request $request)
    {
        return $this->userRepository->loginByQr($request);
    }

    public function notificationsList(Request $request)
    {
        $user = $request->user();
        $notifications = $user->notifications()->paginate(10);
        $user->unreadNotifications->markAsRead();
        return response()->json($notifications);
    }

    public function unreadNotificationsCount(Request $request)
    {
        $user = $request->user();
        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }


    protected function validator(array $data, array $extraValidation = []): \Illuminate\Contracts\Validation\Validator
    {
        return Validator::make($data, $extraValidation + [
                'email' => ['string', 'email', 'max:255', isset($data['id']) ? Rule::unique('users')->ignore($data['id']) : 'unique:users'],
                'phone' => ['string', 'min:8', 'max:15', isset($data['id']) ? Rule::unique('users')->ignore($data['id']) : 'unique:users'],
                'phone_required' => Rule::requiredIf(fn() => !isset($data['email']) && !isset($data['phone'])),
            ], [
            'phone_required' => "phone or email required"
        ]);
    }

    public function registrationSources(): JsonResponse
    {
        $sources = array_map(function (\App\Enums\RegistrationSource $source) {
            return [
                'key' => $source->value,
                'en'  => __('registration_sources.' . $source->value, [], 'en'),
                'ar'  => __('registration_sources.' . $source->value, [], 'ar'),
            ];
        }, \App\Enums\RegistrationSource::cases());

        return response()->json($sources);
    }

    public function sendOTP(Request $request): JsonResponse
    {
        $data = $request->all();
        $data['id'] = $request->user()?->id;
        $validator = $this->validator($data);

        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        $registerController = app(RegisterController::class);

        if (!$registerController->IpCanRegister())
            return response()->json(['message' => 'Too many tries, try again later.'], 400);

        if (!$registerController->sendCodeProcess($data))
            return response()->json(['message' => 'Too many code tries, try again later.'], 400);

        return response()->json(["message" => "Code sent, Please enter the code you have received"]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     */
    public function validateCode(Request $request, $reset = false): JsonResponse
    {
        $data = $request->all();
        $user = $request->user();
        if (!$user)
            return response()->json(['message' => 'User not found'], 400);
        $data['id'] = $user->id;
        $validator = $this->validator($data, ['code' => ['required']]);

        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        $registerController = app(RegisterController::class);
        $isValidCode = $registerController->isValidCode($data);
        if (!$isValidCode)
            return response()->json(['message' => 'Wrong code, try again'], 400);

        $updateData = array_only($data, [ 'email_verified_at', 'phone_verified_at']);

        if (count($updateData))
            $user->update($updateData);

        return response()->json($user);
    }

}
