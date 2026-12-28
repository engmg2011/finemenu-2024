<?php

namespace App\Models\Items\Hotel;

use App\Traits\Featurable;
use App\Traits\Itemable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HotelRoom extends Model
{
    use HasFactory, Itemable, Featurable;

    protected $guarded = ['id'];
    protected $casts = ['units' => 'integer', 'unit_names' => 'array', 'insurance' => 'integer',
        'bedrooms' => 'integer', 'max_guests' => 'integer'];
    public $timestamps = false;
}
