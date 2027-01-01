<?php

namespace App\Http\Controllers;

use App\Constants\PermissionActions;
use App\Constants\PermissionServices;
use App\Models\Business;
use App\Models\Configuration;
use App\Services\BusinessAccess;
use App\Support\BusinessConfigKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ConfigurationsController extends Controller
{
    /**
     * Public route: anyone gets the public keys (OneSignal app ids, timezone, ...).
     * The business's staff with settings access also get the other keys, secrets masked.
     */
    public function getBusinessConfig($businessId)
    {
        $business = Business::findOrFail($businessId);
        $user = auth('sanctum')->user();
        $staff = $user && BusinessAccess::can($user, $business->id, PermissionServices::Settings, PermissionActions::Read);

        return response()->json($business->configurations()->get()
            ->map(fn(Configuration $config) => $config->presentFor($staff))
            ->filter()->values());
    }

    /**
     * Set known keys only, each validated. A null value removes the key; a masked secret sent
     * back unchanged keeps the stored one.
     */
    public function setBusinessConfig(Request $request, $businessId)
    {
        $business = Business::findOrFail($businessId);
        if (!BusinessAccess::can($request->user(), $business->id, PermissionServices::Settings, PermissionActions::Update))
            abort(403, "You don't have permission to change these settings");

        $request->validate([
            'configurations' => 'required|array|max:50',
            'configurations.*.key' => 'required|string|distinct',
            'configurations.*.value' => 'nullable',
        ]);

        $changes = [];
        $errors = [];
        foreach ($request->input('configurations') as $i => $config) {
            $key = $config['key'];
            $value = $config['value'] ?? null;
            if (!BusinessConfigKeys::known($key)) {
                $errors["configurations.$i.key"] = ["Unknown configuration key: $key"];
                continue;
            }
            if (BusinessConfigKeys::isSecret($key) && BusinessConfigKeys::isMasked($value)) {
                continue; // unchanged secret
            }
            if ($value !== null) {
                $validator = Validator::make(['value' => $value], ['value' => BusinessConfigKeys::rules($key)]);
                if ($validator->fails()) {
                    $errors["configurations.$i.value"] = $validator->errors()->get('value');
                    continue;
                }
            }
            $changes[$key] = $value;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($business, $changes) {
            foreach ($changes as $key => $value) {
                if ($value === null) {
                    $business->configurations()->where('key', $key)->delete();
                } else {
                    $business->setConfig($key, is_bool($value) ? (string) (int) $value : (string) $value); // false is "0"
                }
            }
        });

        return $this->getBusinessConfig($business->id);
    }
}
