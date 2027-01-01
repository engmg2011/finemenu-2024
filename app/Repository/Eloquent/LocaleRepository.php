<?php

namespace App\Repository\Eloquent;


use App;
use App\Models\Locales;
use App\Repository\LocaleRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class LocaleRepository extends BaseRepository implements LocaleRepositoryInterface
{
    /**
     * UserRepository constructor.
     * @param Locales $model
     */
    public function __construct(Locales $model) {
        parent::__construct($model);
    }

    public function processLocale(array $data)
    {
        return array_only($data, ['name', 'description', 'locale', 'localizable_type', 'localizable_id']);
    }

    /**
     * Creates single or multiple locales
     * @param Model|null $model
     * @param array $locales
     * @return Boolean
     */
    public function createLocale(Model $model = null, array $locales)
    {
        $dataLocales = [];
        if ($model && count($locales) > 0) {
            foreach ($locales as $singleLocale) {
                // The text always belongs to this model, whatever owner the request sends
                $singleLocale = [
                    'localizable_id' => $model->id,
                    'localizable_type' => get_class($model),
                    'locale' => $singleLocale['locale'] ?? App::getLocale()
                ] + $singleLocale;
                $dataLocales[] = $this->processLocale($singleLocale);
            }
        } else
            $dataLocales = $this->processLocale($locales);
        return $this->model->insert($dataLocales);
    }

    public function updateLocale($id, array $data)
    {
        return $this->model->findOrFail($id)->update($this->processLocale($data));
    }

    /**
     * A text with an id updates that text, one without an id is created.
     * An id that isn't a text of this model is refused (400) before anything is saved.
     *
     * @param $model // The localizable model
     * @param $locales // The locales data
     */
    public function setLocales($model, $locales)
    {
        $this->checkIdsBelongToModel($locales, $model);
        foreach ($locales as &$locale) {
            if (empty($locale['id']))
                $this->createLocale($model, [$locale]);
            else
                // Be noted that locale id sent in locale not model
                $this->updateLocale($locale['id'], [
                    "name" => $locale['name'],
                    "description" => $locale['description'] ?? '',
                    "locale" => $locale['locale'] ?? App::getLocale(),
                    "localizable_type" => get_class($model),
                    "localizable_id" => $model->id
                ]);
        }
    }

    private function checkIdsBelongToModel($locales, $model): void
    {
        $ids = array_filter(array_column($locales, 'id'));
        if (!$ids)
            return;
        $own = $this->model->where(['localizable_type' => get_class($model), 'localizable_id' => $model->id])
            ->whereIn('id', $ids)->pluck('id')->all();
        if ($wrong = array_diff($ids, $own))
            abort(400, "Wrong Data, these locale ids don't belong to this record: " . implode(', ', $wrong));
    }

    public function deleteEntityLocales($model)
    {
        if($model)
            $this->model->where(['localizable_type' => get_class($model), 'localizable_id' => $model->id])->delete();
    }
}
