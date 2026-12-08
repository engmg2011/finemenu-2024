<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Platform admins put a business on a plan by hand (offline payment, comp, legacy, extending a
 * trial). Each change is a new subscription row, so the history is kept.
 */
class BusinessSubscriptionController extends Controller
{
    public function index($id)
    {
        $business = Business::findOrFail($id);
        return response()->json($business->subscriptions()->with('plan')->orderByDesc('id')->get());
    }

    public function create(Request $request, $id)
    {
        $business = Business::findOrFail($id);
        $data = $request->validate([
            'plan' => ['required', 'string', Rule::exists('plans', 'slug')],
            'status' => ['required', Rule::in(BusinessSubscription::STATUSES)],
            'trial_ends_at' => ['nullable', 'date', 'required_if:status,' . BusinessSubscription::TRIALING],
            'current_period_end' => ['nullable', 'date'],
        ]);

        $subscription = $business->subscriptions()->create([
            'plan_id' => Plan::where('slug', $data['plan'])->value('id'),
            'status' => $data['status'],
            'trial_ends_at' => $data['trial_ends_at'] ?? null,
            'current_period_start' => now(),
            'current_period_end' => $data['current_period_end'] ?? null,
            'canceled_at' => $data['status'] === BusinessSubscription::CANCELED ? now() : null,
            'provider' => BusinessSubscription::PROVIDER_MANUAL,
        ]);
        app(\App\Billing\BillingLifecycle::class)->apply($business); // e.g. lift a billing suspension
        return response()->json($subscription->load('plan'), 201);
    }
}
