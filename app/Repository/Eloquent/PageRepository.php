<?php

namespace App\Repository\Eloquent;


use App\Actions\MediaAction;
use App\Models\Page;
use App\Repository\PageRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class PageRepository extends BaseRepository implements PageRepositoryInterface
{
    public static array $modelRelations = ['locales', 'media'];

    public function __construct(Page $model, private LocaleRepository $localeAction, private MediaAction $mediaRepository)
    {
        parent::__construct($model);
    }

    public function process($businessId, $branchId, array $data)
    {
        $data['business_id'] = $businessId;
        $data['branch_id'] = $branchId;
        return array_only($data, ['business_id', 'branch_id', 'slug', 'user_id', 'sort']);
    }

    public function listModel($businessId, $branchId)
    {
        return $this->model::with(['locales'])
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->orderBy('sort')->orderByDesc('id')->paginate(request('per-page', 15));
    }

    public function filter($businessId, $branchId)
    {
        $searchText = request('text');
        return $this->model::with(['locales'])
            ->where('business_id', $businessId)
            ->where(function ($query) use ($searchText) {
                if(!empty($searchText)) {
                    return $query->whereHas('locales', function ($query) use ($searchText) {
                        $query->where('name', 'LIKE', '%' . $searchText . '%')
                            ->orWhere('description', 'LIKE', '%' . $searchText . '%');
                    });
                }
            })
            ->orderBy('sort')->orderByDesc('id')->paginate(request('per-page', 15));
    }

    public function relations($model, $data)
    {
        if (isset($data['locales'])) {
            if (!$this->validateLocalesRelated($model, $data))
                abort(400,'Invalid Locales Data');
            $this->localeAction->setLocales($model, $data['locales']);
        }
        if (isset($data['media']) && count($data['media']))
            $this->mediaRepository->setMedia($model, $data['media']);
    }

    public function createModel($businessId, $branchId, array $data): Model
    {
        $data['user_id'] = $data['user_id'] ?? auth('sanctum')->user()->id;
        $data['slug'] = locales_slug($data['locales']);
        $entity = $this->model->create($this->process($businessId,$branchId, $data));
        $this->relations($entity, $data);
        return $this->model->with(PageRepository::$modelRelations)->find($entity->id);
    }

    /** The page of this branch; 404 for a missing page or one of another branch or business. */
    private function findInBranch($businessId, $branchId, $id): Page
    {
        return $this->model->newQuery()->where('business_id', $businessId)->where('branch_id', $branchId)
            ->findOrFail($id);
    }

    public function updateModel($businessId, $branchId, $id, array $data): Model
    {
        $model = $this->findInBranch($businessId, $branchId, $id);
        // A page stays in its business and branch, and keeps its author
        $model->update(array_only($data, ['slug', 'sort']));
        $this->relations($model, $data);
        return $this->model->with(PageRepository::$modelRelations)->find($model->id);
    }

    public function get($businessId, $branchId, int $id)
    {
        return $this->model->with(PageRepository::$modelRelations)->where('business_id', $businessId)
            ->where('branch_id', $branchId)->findOrFail($id);
    }

    public function destroy($businessId, $branchId, $id): ?bool
    {
        $page = $this->findInBranch($businessId, $branchId, $id);
        $page->locales->each(fn($locale) => $locale->delete());
        return $page->delete();
    }

    public function updateSort($businessId, $branchId, array $data): bool
    {
        $sort = 1;
        foreach ($data['sortedIds'] as $id) {
            // Pages of another branch or business are left as they are
            $this->model->newQuery()->where('business_id', $businessId)->where('branch_id', $branchId)
                ->whereKey($id)->update(['sort' => $sort]);
            $sort++;
        }
        return true;
    }

}
