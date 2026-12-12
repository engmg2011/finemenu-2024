<?php

namespace App\Http\Controllers\Auth;

use App\Actions\SubscriptionAction;
use App\Constants\BusinessTypes;
use App\Constants\RolesConstants;
use App\Enums\RegistrationSource;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\InitRegister;
use App\Models\IpTries;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Repository\Eloquent\BusinessRepository;
use App\Repository\Eloquent\PermissionRepository;
use App\Repository\UserRepositoryInterface;
use App\Services\OtpMailService;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\RegistersUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class RegisterController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Register Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles the registration of new users as well as their
    | validation and creation. By default this controller uses a trait to
    | provide this functionality without requiring any additional code.
    |
    */

    use RegistersUsers;

    /**
     * Where to redirect users after registration.
     *
     * @var string
     */
    protected $redirectTo = RouteServiceProvider::HOME;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(private BusinessRepository      $businessRepository,
                                private UserRepositoryInterface $userRepository,
                                private PermissionRepository    $permissionRepository,
                                private SubscriptionAction      $subscriptionAction)
    {
        $this->middleware('guest');
    }

    /**
     * Get a validator for an incoming registration request.
     *
     * @param array $data
     * @return \Illuminate\Contracts\Validation\Validator
     */
    protected function validator(array $data, array $extraValidation = []): \Illuminate\Contracts\Validation\Validator
    {
        return Validator::make($data, $extraValidation + [
                'email' => ['string', 'email', 'max:255', 'unique:users'],
                'phone' => ['string', 'min:8', 'max:15', 'unique:users'],
                'phone_required' => Rule::requiredIf(fn() => !isset($data['email']) && !isset($data['phone'])),
            ], [
            'phone_required' => "phone or email required"
        ]);
    }


    /**
     * Get a validator for an incoming registration request.
     *
     * @param array $data
     * @return \Illuminate\Contracts\Validation\Validator
     */
    protected function resetValidator(array $data, array $extraValidation = []): \Illuminate\Contracts\Validation\Validator
    {
        return Validator::make($data, $extraValidation + [
                'email' => ['string', 'email', 'max:255'],
                'phone' => ['string', 'min:8', 'max:15'],
                'phone_required' => Rule::requiredIf(fn() => !isset($data['email']) && !isset($data['phone'])),
            ], [
            'phone_required' => "phone or email required"
        ]);
    }

    /**
     * @return bool
     */
    public function IpCanRegister(): bool
    {
        $triesAvailable = 9;
        $tried = IpTries::where('ip', '=', $_SERVER['REMOTE_ADDR'])
            ->where('created_at', '>', Carbon::now()->subMinutes(15))->first();
        if (is_null($tried))
            $tried = IpTries::create(['ip' => $_SERVER['REMOTE_ADDR'], 'tries' => 0]);
        if ($tried->tries < $triesAvailable)
            $tried->update(['tries' => $tried->tries + 1]);
        return $tried->tries < $triesAvailable;
    }

    public function sendOTP($data, $otp)
    {
        \Log::info($otp);
        if(env('APP_ENV') !== 'production'){
            return true;
        }
        if(isset($data['phone']) && $data['phone'] !== "") {
            $sms = app(SmsService::class);
            try {
                $msg = $sms->sendSMS(
                    $data['phone'],
                    'Your OTP code is ' . $otp . '. Do not share it.'
                );
                \Log::info($msg);
                return true;
            }catch (\Exception $e){
                \Log::error($e->getMessage());
                return false;
            }
        }
        else{
            try{
                app(OtpMailService::class)->send(
                    $data['email'],
                    $otp
                );
                return true;
            }catch (\Exception $e){
                \Log::error($e->getMessage());
                return false;
            }
        }

    }

    /**
     * @param $data
     * @return void
     */
    public function sendCodeProcess($data): bool
    {
        // TODO:: create a random code
        $randomCode = random_int(100000, 999999);
        if(!$this->sendOTP($data, $randomCode))
            return false;

        // TODO :: set $available_code_tries = 3
        $available_code_tries = 30;

        $searchArray = (isset($data['phone']) && $data['phone'] !== "") ?
            array_only($data, ['phone']) : array_only($data, ['email']);

        $codeData = InitRegister::where($searchArray)
            ->where('created_at', '>', Carbon::now()->subMinutes(15))
            ->first();
        if (is_null($codeData)) {
            $codeData = InitRegister::create($searchArray +
                [
                    'phone' => $data['phone'] ?? "",
                    'email' => $data['email'] ?? "",
                    'tries_count' => 0,
                    'code' => $randomCode,
                    'created_at' => Carbon::now()
                ]);
        }
        $tries = $codeData->tries_count;
        if ($tries >= $available_code_tries)
            return false;

        // TODO:: send the random code

        $codeData->tries_count = $tries + 1;
        $codeData->code = $randomCode;
        $codeData->save();
        return true;
    }

    /**
     * This method to ve
     * @param Request $request
     * @return JsonResponse
     */
    public function sendCode(Request $request): JsonResponse
    {
        $data = $request->all();
        $validator = $this->validator($data);

        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        if (!$this->IpCanRegister())
            return response()->json(['message' => 'Too many tries, try again later.'], 400);

        if (!$this->sendCodeProcess($data))
            return response()->json(['message' => 'Too many code tries, try again later.'], 400);

        return response()->json(["message" => "Code sent, Please enter the code you have received"]);
    }

    function userFromData($data)
    {
        return User::where(function ($query) use ($data) {
            if (isset($data['phone']) && $data['phone'] !== "")
                return $query->where('phone', $data['phone']);
            if (isset($data['email']) && $data['email'] !== "")
                return $query->where('email', $data['email']);
        })->with('settings')->first();
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->all();
        $validator = $this->resetValidator($data);

        if (!$this->userFromData($data))
            return response()->json(['message' => 'User not found'], 400);

        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        if (!$this->IpCanRegister())
            return response()->json(['message' => 'Too many tries, try again later.'], 400);

        if (!$this->sendCodeProcess($data))
            return response()->json(['message' => 'Too many code tries, try again later.'], 400);

        return response()->json(["message" => "Code sent, Please enter the code you have received"]);
    }

    public function isValidCode(&$data)
    {
        $verifying = "";
        $matching = InitRegister::where(function ($query) use (&$data, &$verifying) {
                if (isset($data['phone']) && $data['phone'] !== "") {
                    $verifying = "phone";
                    return $query->where('phone', $data['phone']);
                }
                if (isset($data['email']) && $data['email'] !== "") {
                    $verifying = "email";
                    return $query->where('email', $data['email']);
                }
            })
            ->where('created_at', '>', Carbon::now()->subMinutes(15))
            ->where('code', $data['code'])->first();

        if($matching !== null){
            switch ($verifying){
                case "email":
                    $data['email_verified_at'] = Carbon::now();
                    break;
                case "phone":
                    $data['phone_verified_at'] = Carbon::now();
                    break;
            }
        }
        return $matching !== null;
    }


    /**
     * @param Request $request
     * @return JsonResponse
     */
    public function validateCode(Request $request, $reset = false): JsonResponse
    {
        $data = $request->all();
        $validator = $reset ? $this->resetValidator($data, ['code' => ['required']]) :
            $this->validator($data, ['code' => ['required']]);
        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        $isValidCode = $this->isValidCode($data);
        if (!$isValidCode)
            return response()->json(['message' => 'Wrong code, try again'], 400);

        if ($reset) {
            $user = $this->userFromData($data);
            if (!$user)
                return response()->json(['message' => 'User not found'], 400);

            $updateData = array_only($data, ['password' , 'email_verified_at', 'phone_verified_at']);

            if (isset($data['password'])) {
                $updateData['password'] = bcrypt($data['password']);
                $user->tokens()->delete();
            }

            if(count($updateData))
                $user->update($updateData);

            $token = $user->createToken('authToken');
            $device = $this->userRepository->userDevice($request, $user, $token);
            $user['token'] = $token->plainTextToken;
            $user['device'] = $device;
            return response()->json($user);
        }
        return response()->json(['message' => 'success']);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     */
    public function resetPassword(Request $request): JsonResponse
    {
        return $this->validateCode($request, true);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->all();
        $validator = $this->validator($data, [
            'name' => ['required', 'string', 'max:255'],
            'password' => 'required|confirmed|min:8',
            'code' => 'required',
            // Business sign-up: both or neither (one alone used to create a plain user silently)
            'businessName' => ['required_with:businessType', 'nullable', 'string', 'min:2', 'max:100',
                'regex:/[\pL\pN]/u'],
            'businessType' => ['required_with:businessName', 'nullable', Rule::in(BusinessTypes::all())],
        ]);
        if ($validator->fails())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        if (!$this->IpCanRegister())
            return response()->json(['message' => 'error occurred', 'errors' => $validator->errors()], 400);

        $isValidCode = $this->isValidCode($data);
        if (!$isValidCode)
            return response()->json(['message' => 'Wrong code, try again'], 400);

        $data['type'] = "";

        // Detect registration source from explicit param or fallback to mobile_app (API default)
        if (!isset($data['registration_source'])) {
            $source = $request->header('X-App-Source', $request->input('source', 'mobile_app'));
            $data['registration_source'] = match($source) {
                'webapp'     => RegistrationSource::WEB_APP->value,
                'dashboard'  => RegistrationSource::DASHBOARD->value,
                default      => RegistrationSource::MOBILE_APP->value,
            };
        }

        if (!isset($data['email']) || empty($data['email']))
            $data['email'] = $data['phone'] . '@' . config('app.domain');

        if (isset($data['businessName']) && isset($data['businessType'])) {
            $data['dashboard_access'] = true;
            $data['is_employee'] = true;
        }

        if (isset($data['bid'])) {
            $data['business_id'] = Branch::where('slug',$data['bid'])->first()?->business_id ?? '';
        }

        // User, owner role, business, menu, branch and permissions: all or nothing
        [$user, $token] = DB::transaction(function () use ($data, $request) {
            $user = $this->userRepository->createModel($data);
            if (isset($data['businessName']) && isset($data['businessType'])) {
                $user->assignRole(RolesConstants::BUSINESS_OWNER);
                $this->businessRepository->registerNewOwner($request, $user);
            }
            return [$user, $user->createToken('API Token')];
        });

        // Create subscription
        // $this->createSubscription($user);

        $device = $this->userRepository->userDevice($request, $user, $token);
        $user['device'] = $device;

        // TODO:: Notify user on his accounts
        return response()->json($user->toArray() + ['token' => $token->plainTextToken, 'is_admin' => false]);
    }

}
