<?php

namespace App\Repository\Eloquent\Itemable\Hotels;


use App\Models\Items\Hotel\HotelService;
use App\Models\Items\Influencer\InfluencerService;
use App\Models\User;
use App\Repository\Eloquent\BaseRepository;
use App\Repository\FeatureRepositoryInterface;
use App\Repository\ItemableInterfaces\Hotel\HotelServiceRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class HotelServiceRepository extends BaseRepository implements HotelServiceRepositoryInterface
{

    public function __construct(HotelService $model, private readonly FeatureRepositoryInterface $featureRepository)
    {
        parent::__construct($model);
    }

    public function process(array $data)
    {
        if(isset($data['provider_employee_ids']) && is_array($data['provider_employee_ids'])){
            $userBusinessIds = User::whereIn('id', $data['provider_employee_ids'])
                ->groupBy('business_id')
                ->pluck('business_id')->toArray();
            $businessId = (int) request()->route('businessId');

            if(count($userBusinessIds) > 1 || (isset($userBusinessIds[0]) && $userBusinessIds[0] !== $businessId) ){
                abort(400, "Wrong Data");
            }
        }
        return array_only($data, ['item_id','duration',"provider_employee_ids"]);
    }

    public function relations($model , array $data)
    {
        if(isset($data['featuresData']))
            $this->featureRepository->setFeatures($model, $data['featuresData']);

    }

    public function createModel(array $data): Model
    {
        $model = $this->model->create($this->process($data));
        $this->relations($model, $data);
        return $model;
    }

    public function updateModel($id, array $data): Model
    {
        $model = $this->model->findOrFail($id);
        $model->update($this->process($data));
        $this->relations($model, $data);
        return $this->model->find($model->id);
    }

    public function set(array $data): Model
    {
        if (isset($data['id']))
            return $this->updateModel($data['id'], $data);
        else
            return $this->create($data);
    }


}
