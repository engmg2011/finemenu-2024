<?php

namespace App\Repository\Eloquent;


use App\Models\Price;
use App\Repository\PriceRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class PriceRepository extends BaseRepository implements PriceRepositoryInterface
{
    /**
     * UserRepository constructor.
     * @param Price $model
     */
    public function __construct(Price $model, private LocaleRepository $localeRepository)
    {
        parent::__construct($model);
    }


    public function process(array $data): array
    {
        return array_only($data, ['user_id', 'price', 'priceable_id', 'priceable_type', 'day_type']);
    }

    public function create(array $data): Model
    {
        \Log::debug(["will create " => $data]);
        $model = $this->model->create($this->process($data));
        if (isset($data['locales']))
            $this->localeRepository->setLocales($model, $data['locales']);
        return $model;
    }

    public function update($id, $data): Model
    {
        $model = tap($this->model->findOrFail($id))
            ->update($this->process($data));
        $this->localeRepository->setLocales($model, $this->matchTexts($model, $data['locales']));
        return $model;
    }

    /**
     * A price has one text per language: a text sent without its id replaces the saved one in
     * the same language (and any copies of it) instead of being added next to it.
     */
    private function matchTexts(Model $price, array $locales): array
    {
        $saved = $price->locales()->orderBy('id')->get();
        $sentIds = array_filter(array_column($locales, 'id'));
        foreach ($locales as &$locale) {
            if (!empty($locale['id']))
                continue;
            $same = $saved->whereNotIn('id', $sentIds)->where('locale', $locale['locale'] ?? app()->getLocale());
            if (!$text = $same->pop())
                continue;
            $price->locales()->whereKey($same->modelKeys())->delete();
            $locale = ['id' => $text->id] + $locale + ['name' => $text->name, 'description' => $text->description];
        }
        return $locales;
    }

    public function setPrices(&$model, $prices, bool $create = false)
    {

        foreach ($prices as &$price) {
            if ($create) {
                $price['id'] = null;
                foreach ($price['locales'] as &$locale) {
                    $locale['id'] = null;
                }
            }
            $price['priceable_id'] = $model['id'];
            $price['priceable_type'] = get_class($model);
            $price['user_id'] = auth('sanctum')->user()->id;

            // A price id of another record is ignored: that price stays untouched and the model gets a new one
            if (!empty($price['id']) && $this->model->where(array_only($price, ['id', 'priceable_id', 'priceable_type']))->exists())
                $this->update($price['id'], $price);
            else
                $this->create($price);
        }
    }

    /**
     * @return mixed
     */
    public function list()
    {
        return Price::with('locales')->orderByDesc('id')->paginate(request('per-page', 15));
    }

    public function get(int $id)
    {
        return Price::with('locales')->find($id);
    }

    public function destroy($id): ?bool
    {
        $this->localeRepository->deleteEntityLocales(Price::find($id));
        return $this->delete($id);
    }
}
