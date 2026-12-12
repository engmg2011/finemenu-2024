<?php


namespace App\Models;


use App\Traits\Localizable;
use App\Constants\RolesConstants;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * App\Models\Media
 *
 * @property int $id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string $src
 * @property string $type
 * @property string $mediable_type
 * @property int $mediable_id
 * @property int $user_id
 * @property string|null $slug
 * @property-read Collection<int, \App\Models\Locales> $locales
 * @property-read int|null $locales_count
 * @property-read Model|\Eloquent $mediable
 * @property-read \App\Models\User $user
 * @method static Builder|Media newModelQuery()
 * @method static Builder|Media newQuery()
 * @method static Builder|Media query()
 * @method static Builder|Media whereCreatedAt($value)
 * @method static Builder|Media whereId($value)
 * @method static Builder|Media whereMediableId($value)
 * @method static Builder|Media whereMediableType($value)
 * @method static Builder|Media whereSlug($value)
 * @method static Builder|Media whereSrc($value)
 * @method static Builder|Media whereType($value)
 * @method static Builder|Media whereUpdatedAt($value)
 * @method static Builder|Media whereUserId($value)
 * @mixin Eloquent
 */
class Media extends Model
{
    use \App\Tenancy\BelongsToTenantThroughParent;
    protected static string $tenantParent = 'mediable';
    protected static array $tenantParentTypes = [
        \App\Models\Business::class, \App\Models\Branch::class, \App\Models\Menu::class, \App\Models\Category::class, \App\Models\Item::class, \App\Models\Page::class, \App\Models\User::class, \App\Models\DietPlan::class, \App\Models\Event::class, \App\Models\Addon::class, \App\Models\Service::class,
    ];

    use Localizable;

    protected $guarded = ['id'];
    protected $hidden = ['created_at', 'updated_at', 'mediable_id' , 'mediable_type'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Models media may be attached to, resolved to a business.
     * Anything outside this list can not be targeted from the API.
     */
    public const BUSINESS_MEDIABLES = [
        Business::class, Category::class, Menu::class, Branch::class,
        User::class, DietPlan::class, Item::class,
    ];

    /**
     * Business a mediable model belongs to, or null when it can't be resolved.
     */
    public static function businessIdOf(?Model $model): ?int
    {
        if (!$model) return null;
        if ($model instanceof Business) return (int) $model->id;
        if ($model instanceof Item) {
            $category = $model->category;
            return self::businessIdOf($category);
        }
        if ($model instanceof Category) {
            $id = $model->business_id ?? $model->menu?->business_id;
            return $id === null ? null : (int) $id;
        }
        if (in_array(get_class($model), self::BUSINESS_MEDIABLES, true)
            && $model->business_id !== null) {
            return (int) $model->business_id;
        }
        return null;
    }

    private static function isAdmin(User $user): bool
    {
        return $user->hasRole(RolesConstants::ADMIN);
    }

    /**
     * Can this user attach media to the given mediable (type + id)?
     */
    public static function userCanTarget(User $user, ?string $type, $id): bool
    {
        if (!$type || !$id || !in_array($type, self::BUSINESS_MEDIABLES, true)) return false;
        $target = $type::find($id);
        if (!$target) return false;
        if (self::isAdmin($user)) return true;
        $businessId = self::businessIdOf($target);
        return $businessId !== null && $businessId === (int) $user->business_id;
    }

    /**
     * Can this user read / change / delete this media record?
     */
    public function isManageableBy(User $user): bool
    {
        if (self::isAdmin($user)) return true;
        if (in_array($this->mediable_type, self::BUSINESS_MEDIABLES, true)) {
            $businessId = self::businessIdOf($this->mediable);
            return $businessId !== null && $businessId === (int) $user->business_id;
        }
        // Not attached to a known business model: only the uploader
        return (int) $this->user_id === (int) $user->id;
    }

    /**
     * Limit a query to the media the user is allowed to see.
     */
    public function scopeManageableBy(Builder $query, User $user): Builder
    {
        if (self::isAdmin($user)) return $query;
        $bid = (int) $user->business_id;
        return $query->where(function (Builder $q) use ($user, $bid) {
            $q->where(fn($q) => $q->where('user_id', $user->id)
                ->whereNotIn('mediable_type', self::BUSINESS_MEDIABLES))
                ->orWhereHasMorph('mediable', [Business::class], fn($m) => $m->where('id', $bid))
                ->orWhereHasMorph('mediable', [Menu::class, Branch::class, User::class, DietPlan::class],
                    fn($m) => $m->where('business_id', $bid))
                ->orWhereHasMorph('mediable', [Category::class],
                    fn($m) => $m->where('business_id', $bid)
                        ->orWhereHas('menu', fn($menu) => $menu->where('business_id', $bid)))
                ->orWhereHasMorph('mediable', [Item::class],
                    fn($m) => $m->whereHas('category', fn($c) => $c->where('business_id', $bid)
                        ->orWhereHas('menu', fn($menu) => $menu->where('business_id', $bid))));
        });
    }

    public function mediable()
    {
        return $this->morphTo();
    }

    public function getSrcAttribute($src)
    {
        if($this->type === 'youtube') return $src;

        if ( strpos($src, "http:") === 0 ||  strpos($src, "https:") === 0 )
            $src = str_replace("http:", "https:", $src);
        else $src = url($src);

        $src = str_replace("https://api.finemenu.net", "https://api.menu-ai.net", $src);
        $src = str_replace("https://api-shalehi.menu-ai.net", "https://api.shalehi.com", $src);

        return $src;
    }


}
