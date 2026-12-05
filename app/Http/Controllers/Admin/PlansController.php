<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Platform admins manage plans (routes are admin-only). Plans are never deleted: deactivate them. */
class PlansController extends Controller
{
    public function index()
    {
        return response()->json(Plan::orderBy('price')->get()->each->makeVisible('provider_ids'));
    }

    public function create(Request $request)
    {
        $plan = Plan::create($this->validated($request, null));
        return response()->json($plan->makeVisible('provider_ids'), 201);
    }

    public function update(Request $request, $id)
    {
        $plan = Plan::findOrFail($id);
        $plan->update($this->validated($request, $plan));
        return response()->json($plan->makeVisible('provider_ids'));
    }

    private function validated(Request $request, ?Plan $plan): array
    {
        $required = $plan ? 'sometimes' : 'required';
        $data = $request->validate([
            'slug' => [$required, 'string', 'max:64', 'regex:/^[a-z0-9-]+$/', Rule::unique('plans', 'slug')->ignore($plan?->id)],
            'name' => [$required, 'string', 'max:255'],
            'price' => [$required, 'numeric', 'min:0', 'max:9999999'],
            'currency' => ['sometimes', 'string', 'size:3', 'alpha'],
            'interval' => ['sometimes', Rule::in(['month', 'year'])],
            'limits' => ['sometimes', 'nullable', 'array:' . implode(',', Plan::LIMITS)],
            'limits.*' => ['nullable', 'integer', 'min:0'],
            'features' => ['sometimes', 'nullable', 'array'],
            'features.*' => ['string', Rule::in(Plan::FEATURES)],
            'is_public' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'provider_ids' => ['sometimes', 'nullable', 'array'],
            'provider_ids.*' => ['nullable', 'string', 'max:255'],
        ]);
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        return $data;
    }
}
