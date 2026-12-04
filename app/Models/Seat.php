<?php

namespace App\Models;

use App\Traits\Localizable;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * App\Models\Seat
 *
 * @property int $id
 * @property int|null $area_id
 * @property int $sort
 * @property-read Collection<int, Locales> $locales
 * @property-read int|null $locales_count
 * @method static Builder|Seat newModelQuery()
 * @method static Builder|Seat newQuery()
 * @method static Builder|Seat query()
 * @method static Builder|Seat whereAreaId($value)
 * @method static Builder|Seat whereId($value)
 * @method static Builder|Seat whereSort($value)
 * @mixin Eloquent
 */
class Seat extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use HasFactory, Localizable;

    protected $guarded = ['id'];
    public $timestamps = false;

    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * A seat belongs to the business of its area. While a tenant is set, the area lookup
     * is scoped, so a seat can't be put into another business's area.
     */
    protected static function booted(): void
    {
        static::saving(function (Seat $seat) {
            if (!$seat->area_id || (!$seat->isDirty('area_id') && $seat->business_id !== null)) {
                return;
            }
            $area = Area::find($seat->area_id);
            if (!$area) {
                if (\App\Tenancy\TenantContext::active())
                    abort(404, 'Area not found');
                return;
            }
            $seat->business_id = $area->business_id;
        });
    }
}
