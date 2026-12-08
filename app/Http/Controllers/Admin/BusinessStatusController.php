<?php

namespace App\Http\Controllers\Admin;

use App\Constants\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Tenancy\TenantResponseCache;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Platform admins: see and change a business's lifecycle status (routes are admin-only). */
class BusinessStatusController extends Controller
{
    public function show($id)
    {
        $business = Business::findOrFail($id);
        return response()->json($this->present($business));
    }

    public function update(Request $request, $id)
    {
        $business = Business::findOrFail($id);
        $data = $request->validate([
            'status' => ['required', Rule::in(BusinessStatus::ALL)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $business->forceFill([
            'status' => $data['status'],
            'status_reason' => $data['reason'] ?? null,
            'status_changed_at' => now(),
            'billing_suspended_at' => null, // set by an admin: billing won't lift or replace it
        ])->save();

        // Cached public pages (menus, branch pages) must not keep serving a blocked business
        TenantResponseCache::clear($business->id);

        return response()->json($this->present($business));
    }

    private function present(Business $business): array
    {
        return [
            'id' => $business->id,
            'status' => $business->status,
            'reason' => $business->status_reason,
            'changed_at' => $business->status_changed_at,
            'by_billing' => $business->billing_suspended_at !== null,
        ];
    }
}
