<?php

namespace App\Models\Items\Hotel;

use App\Traits\Featurable;
use App\Traits\Itemable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HotelService extends Model
{
    use HasFactory, Itemable, Featurable;

    protected $guarded = ['id'];
    protected $casts = ['duration' => 'integer', 'max_bookings' => 'integer', 'provider_employee_ids' => 'array'];
    protected $hidden = ['created_at', 'updated_at'];
    public $timestamps = false;

    /** Without both a limit and a duration (minutes) the service can always be booked. */
    public function hasBookingLimit(): bool
    {
        return $this->max_bookings > 0 && $this->duration > 0;
    }
}
