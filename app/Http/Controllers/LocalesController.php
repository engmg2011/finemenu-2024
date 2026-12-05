<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Repository\Eloquent\LocaleRepository;
use Illuminate\Http\Request;

class LocalesController extends Controller
{
    public function __construct(public LocaleRepository $repository)
    {
    }

    public function createModel(Request $request)
    {
        $data = $request->all();
        $model = Item::first();
        $data['localizable_id'] = $model->id;
        $data ['localizable_type'] = get_class($model);
        return response()->json($this->repository->create($data));
    }

    public function delete($id)
    {
        $locale = \App\Models\Locales::findOrFail($id);
        // Under a tenant, only translations of the tenant's own records
        if (\App\Tenancy\TenantContext::active()) {
            $parent = $locale->localizable; // tenant-scoped parents of other businesses resolve to null
            $tenantId = \App\Tenancy\TenantContext::id();
            $owned = match (true) {
                $parent === null => false,
                $parent instanceof \App\Models\Business => (int) $parent->getKey() === $tenantId,
                $parent instanceof \App\Models\User => (int) $parent->business_id === $tenantId,
                default => in_array(get_class($parent), \App\Tenancy\TenantModels::ownedTypes(), true),
            };
            if (!$owned)
                abort(404, 'Locale not found');
        }
        return response()->json($this->repository->delete($id));
    }

}
