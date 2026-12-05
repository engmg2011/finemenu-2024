<?php

namespace App\Repository\Eloquent;

use App\Constants\CategoryTypes;
use App\Models\Menu;
use App\Repository\MenuRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class MenuRepository extends BaseRepository implements MenuRepositoryInterface
{

    public function __construct(Menu $model, private LocaleRepository $localeAction)
    {
        parent::__construct($model);
    }

    public function listModel($businessId)
    {
        return $this->model::with(['locales'])
            ->where('business_id', $businessId)
            ->orderByDesc('id')->paginate(request('per-page', 15));
    }

    public static array $modelRelations = ['locales'];

    public function process($businessId, array $data)
    {
        return array_only($data, ['slug', 'name', 'business_id', 'sort', 'user_id', 'type', 'last_updated_at']);
    }

    public function relations($model, $data)
    {
        if (isset($data['locales'])) {
            if (!$this->validateLocalesRelated($model, $data))
                abort(400, 'Invalid Locales Data');
            $this->localeAction->setLocales($model, $data['locales']);
        }
    }

    public function createModel($businessId, array $data): Model
    {
        $data['user_id'] = $data['user_id'] ?? auth('sanctum')->user()->id;
        if (!isset($data['name']) && isset($data['locales']))
            $data['name'] = $data['locales'][0]['name'];
        // A new business's first menu shares the business slug (picked free in all tables)
        $reuse = !empty($data['reuse_slug']) && isset($data['slug'])
            && !\App\Models\Menu::withoutGlobalScopes()->where('slug', $data['slug'])->exists();
        if (!$reuse)
            $data['slug'] = $this->createMenuId($data['name'], auth('sanctum')->user()->email ?? $data['email']);
        $entity = $this->model->create($this->process($businessId, $data));
        $this->relations($entity, $data);
        return $this->model->with(MenuRepository::$modelRelations)->find($entity->id);
    }

    public function updateModel($businessId, $id, array $data): Model
    {
        $model = tap($this->model->findOrFail($id))
            ->update($this->process($businessId, $data));
        $this->relations($model, $data);
        return $this->model->with(MenuRepository::$modelRelations)->find($model->id);
    }

    public function sort($businessId, $data)
    {
        $sort = 1;
        foreach ($data['sortedIds'] as $id) {
            $this->model->whereId($id)->update(['sort' => $sort]);
            $sort++;
        }
        return true;
    }


    public function fullMenu($id)
    {
        return Menu::with(['settings', 'media', 'locales'
        ])->with('categories', function ($query) {
            $query->whereIn('type', [CategoryTypes::SERVICE, CategoryTypes::PRODUCT])
                ->with([
                    'childrenNested',
                    'locales',
                    'settings',
                    'media',
                    'items.locales',
                    'items.addons.locales',
                    'items.addons.locales',
                    'items.discounts.locales',
                    'items.media',
                    'items.holidays.locales',
                    'items.prices.locales',
                    'items.itemable.features.locales'
                ]);
        })->find($id);
    }

    public function get($businessId, int $id)
    {
        return $this->model->with(MenuRepository::$modelRelations)->find($id);
    }

    public function destroy($businessId, $id): ?bool
    {
        $this->model->where(['business_id' => $businessId])->findOrFail($id)->locales->map(fn($locale) => $locale->delete());
        return $this->delete($id);
    }

    public function createMenuId(string $businessName, string|null $email = null): string
    {
        $businessName = str_replace(' ', '-', $businessName);
        $businessName = str_replace('.', '-', $businessName);
        $businessName = str_replace('@', '-', $businessName);
        $businessName = urlencode($businessName);
        $base = strtolower($businessName);
        // Business, menu and branch slugs are each unique platform-wide: free in all three, unscoped
        $taken = fn(string $slug) => \App\Models\Menu::withoutGlobalScopes()->where('slug', $slug)->exists()
            || \App\Models\Business::where('slug', $slug)->exists()
            || \App\Models\Branch::withoutGlobalScopes()->where('slug', $slug)->exists();
        $slug = $base;
        for ($n = 2; $taken($slug); $n++) {
            $slug = "$base-$n";
        }
        return $slug;
    }

}
