<?php

namespace App\Repository\Eloquent;


use App\Actions\MediaAction;
use App\Actions\SubscriptionAction;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\DietPlan;
use App\Models\Item;
use App\Models\Package;
use App\Models\User;
use App\Repository\BusinessRepositoryInterface;
use App\Repository\MenuRepositoryInterface;
use App\Services\BusinessService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class BusinessRepository extends BaseRepository implements BusinessRepositoryInterface
{
    public static $modelRelations = ['locales', 'branches.locales', 'branches.menu.locales',
        'media', 'settings', 'contents', 'branches.settings', 'branches.menu.settings'];

    public function __construct(Business                                 $model,
                                private readonly MediaAction             $mediaAction,
                                private readonly LocaleRepository        $localeAction,
                                private readonly SettingRepository       $settingAction,
                                private readonly BusinessService         $businessService,
                                private readonly MenuRepositoryInterface $menuRepository,
                                private readonly SubscriptionAction      $subscriptionAction,
                                private readonly PermissionRepository    $permissionRepository,
                                private readonly PriceRepository         $priceRepository,
                                private readonly ItemRepository          $itemRepository,
                                private readonly BranchRepository        $branchRepository,
                                private readonly CategoryRepository      $categoryRepository
    )
    {
        parent::__construct($model);
    }

    public function process(&$data): array
    {
        return array_only($data, ['name', 'user_id', 'passcode', 'creator_id', 'slug', 'type']);
    }

    public function createModel(array $data): Model
    {
        $data['user_id'] = $data['user_id'] ?? auth('sanctum')->user()->id;
        if (!isset($data['name']) && isset($data['locales']))
            $data['name'] = $data['locales'][0]['name'];
        $data['slug'] = $this->menuRepository->createMenuId($data['name'], auth('sanctum')->user()->email ?? $data['email']);

        $model = $this->model->create($this->process($data));
        $this->setModelRelations($model, $data);

        // Give permission to owner
        $userId = $data['user_id'] ?? auth('sanctum')->id();
        $this->permissionRepository->createBusinessPermission($model->id, User::find($userId));

        // business type different from menu type
        unset($data['type']);
        $this->businessService->createMenuAndBranch($model, $data);

        return $model;
    }

    public function setModelRelations(&$model, &$data)
    {
        if (isset($data['locales']))
            $this->localeAction->setLocales($model, $data['locales']);
        if (isset($data['media']) && count($data['media']))
            $this->mediaAction->setMedia($model, $data['media']);
        if (isset($data['settings']) && count($data['settings']))
            $this->settingAction->set($model, $data['settings']);
    }

    public function updateModel($id, array $data): Model
    {
        $model = tap($this->model->findOrFail($id))
            ->update($this->process($data));
        $this->setModelRelations($model, $data);
        return $model;
    }

    /**
     * @return mixed
     */
    /** Every business, for the platform admin panel (the route is admin-only); ?status=, ?type=, ?search= */
    public function list()
    {
        return Business::with(BusinessRepository::$modelRelations)
            ->when(request('status'), fn($q, $status) => $q->where('status', $status))
            ->when(request('type'), fn($q, $type) => $q->where('type', $type))
            ->when(request('search'), fn($q, $search) => $q->where(fn($w) => $w
                ->where('name', 'like', '%' . $search . '%')->orWhere('slug', 'like', '%' . $search . '%')))
            ->orderByDesc('id')->paginate(min((int) request('per-page', 15), 100));
    }

    /**
     * @return mixed
     */
    public function businessList()
    {
        return Business::with(BusinessRepository::$modelRelations)
            ->where(function ($query) {
                if (\request('type'))
                    $query->where('type', request('type'));
            })
            ->where('app_hidden', false)
            ->whereIn('status', \App\Constants\BusinessStatus::OPERATING)
            ->orderByDesc('id')->paginate(request('per-page', 15));
    }

    public function getModel(int $id)
    {
        return Business::with(BusinessRepository::$modelRelations)->find($id);
    }

    public function dietMenu($menu, $branch): array
    {
        $business = Business::with(['locales', 'media', 'settings'])->find($menu->business_id);
        $plans = DietPlan::with(['locales', 'prices', 'prices.locales', 'media', 'discounts'])
            ->find($menu->id);
        $categories = Category::whereNull('parent_id')
            ->with(['locales', 'media', 'children.locales', 'children.children.locales'])
            ->where('menu_id', $menu->id)->get();
        return compact('business', 'branch', 'plans', 'categories');
    }

    public function registerNewOwner(Request $request, $user)
    {
        $businessData = $this->businessService->registerationBusinessData($request, $user);
        // create a business and assign owner permission
        $business = $this->createModel($businessData);
        // Self-service sign-ups start on a trial (see config/saas.php)
        $business->forceFill(['status' => \App\Constants\BusinessStatus::TRIAL, 'status_changed_at' => now()])->save();
        $trialPlan = config('saas.trial_plan');
        $business->subscriptions()->create([
            'plan_id' => $trialPlan ? \App\Models\Plan::where('slug', $trialPlan)->value('id') : null,
            'status' => \App\Models\BusinessSubscription::TRIALING,
            'trial_ends_at' => now()->addDays(config('saas.trial_days')),
            'current_period_start' => now(),
            'provider' => \App\Models\BusinessSubscription::PROVIDER_MANUAL,
        ]);
        $user->update(['business_id' => $business->id]);
        // To allow dashboard pages access
        $this->setOwnerAllServicesPermissions($business->id, $user->id);
    }

    public function setOwnerAllServicesPermissions($businessId , $userId)
    {
        \request()->request->add(['dashboard_access' => true]);
        \request()->request->add(['businessId' => $businessId]);
        $branchId = Branch::where('business_id', $businessId)->first()->id;
        $this->permissionRepository->setUserPermissions($branchId, $userId, [], true);
    }

    public function deleteItem(Item $item)
    {
        foreach ($item->media as $mediaItem) {
            $this->mediaAction->delete($mediaItem->id);
        }
        foreach ($item->prices as $price) {
            $this->priceRepository->destroy($price->id);
        }
        $this->itemRepository->destroy($item->id);
    }

    public function destroy($id)
    {
        // Platform admins only (was a hardcoded email address)
        if (!\App\Services\BusinessAccess::isAdmin(auth('sanctum')->user()))
            abort(403);

        $business = Business::with(BusinessRepository::$modelRelations)->find($id);
        if($business){
            // Delete Menus
            $business->menus->map(function ($menu) {
                // Delete Categories
                $menu->categories->map(function (Category $category) {
                    // Delete Categories children
                    $category->children->map(function (Category $child) {
                        $child->items->map(function ($item) {
                            $this->deleteItem($item);
                        });
                        $this->categoryRepository->destroy($child->id);
                    });
                    $category->items->map(function ($item) {
                        $this->deleteItem($item);
                    });
                    $this->categoryRepository->destroy($category->id);
                });
            });
            // Delete Branches
            $business->branches->map(function ($branch) use ($id) {
                $this->branchRepository->destroy( $id , $branch->id);
            });
            // Delete owner
            $business->user->delete();
            // Delete Locales
            $this->localeAction->deleteEntityLocales($business);
            // Delete Business
            $this->model->delete();
            return "Deleted successfully";
        }
        return "Not found";
    }


    /**
     * @param $user
     * @return void
     */
    public function createSubscription($user): void
    {
        // Create subscription and assign trial package
        $package = Package::where('slug', 'trial')->first();
        $expiry = (new Carbon())->addDays($package->days)->format('Y-m-d H:i:s');
        $this->subscriptionAction->create(['creator_id' => $user->id, 'user_id' => $user->id,
            'package_id' => $package->id, 'from' => Carbon::now(), 'to' => $expiry]);
    }
}
