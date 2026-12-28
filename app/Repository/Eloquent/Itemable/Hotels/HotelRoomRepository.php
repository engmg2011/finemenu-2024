<?php

namespace App\Repository\Eloquent\Itemable\Hotels;


use App\Models\Items\Hotel\HotelRoom;
use App\Repository\Eloquent\BaseRepository;
use App\Repository\FeatureRepositoryInterface;
use App\Repository\ItemableInterfaces\Hotel\HotelRoomRepositoryInterface;
use Illuminate\Database\Eloquent\Model;

class HotelRoomRepository extends BaseRepository implements HotelRoomRepositoryInterface
{

    public function __construct(HotelRoom $model, private readonly FeatureRepositoryInterface $featureRepository)
    {
        parent::__construct($model);
    }

    public function process(array $data)
    {
        // a room without units is a room with one unit
        if (array_key_exists('units', $data))
            $data['units'] = max(1, (int)$data['units']);

        return array_only($data, ['item_id', 'units', 'unit_names', 'insurance', 'bedrooms', 'max_guests']);
    }

    public function relations($model, array $data)
    {
        if (isset($data['featuresData']))
            $this->featureRepository->setFeatures($model, $data['featuresData']);
    }

    public function createModel(array $data): Model
    {
        $model = $this->model->create($this->process($data));
        $this->relations($model, $data);
        return $model->refresh();
    }

    public function updateModel($id, array $data): Model
    {
        $model = $this->model->findOrFail($id);
        $model->update($this->process($data));
        $this->relations($model, $data);
        return $model->refresh();
    }

    public function set(array $data): Model
    {
        // the item decides which room is changed, not an id from the request
        $room = $this->model->where('item_id', $data['item_id'])->first();
        return $room ? $this->updateModel($room->id, $data) : $this->createModel($data);
    }

}
