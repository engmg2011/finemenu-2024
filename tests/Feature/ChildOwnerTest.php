<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Discount;
use App\Models\Item;
use App\Models\Media;
use App\Models\Menu;
use App\Models\Price;
use App\Models\User;
use App\Repository\Eloquent\ItemRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Prices, discounts and media can only be saved through the record that owns them. Needs the MySQL "testing" database. */
class ChildOwnerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Item $item;
    private Item $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'log', 'responsecache.cache_store' => 'array']);
        $this->user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']);
        Sanctum::actingAs($this->user);
        $this->item = $this->item('mine');
        $this->foreign = $this->item('other');
    }

    private function item(string $slug): Item
    {
        $business = Business::create(['name' => $slug, 'slug' => $slug, 'type' => 'restaurant', 'user_id' => $this->user->id]);
        $menu = Menu::create(['slug' => $slug, 'business_id' => $business->id, 'user_id' => $this->user->id]);
        Branch::create(['slug' => $slug, 'business_id' => $business->id, 'menu_id' => $menu->id]);
        $category = Category::create(['user_id' => $this->user->id, 'menu_id' => $menu->id, 'business_id' => $business->id]);
        return app(ItemRepository::class)->create(['category_id' => $category->id,
            'prices' => [['price' => 200, 'locales' => [['name' => 'Large', 'locale' => 'en']]]],
            'discounts' => [['amount' => 10, 'type' => 'value', 'locales' => [['name' => 'Summer', 'locale' => 'en']]]],
            'media' => [['src' => "https://img.test/$slug.jpg", 'type' => 'image']]]);
    }

    private function save(array $data): void
    {
        app(ItemRepository::class)->updateModel($this->item->id, $data);
    }

    /** Everything saved for the item, straight from the database. */
    private function saved(Item $item): array
    {
        $rows = fn($query) => $query->reorder('id')->with('locales')->get()
            ->map(fn($row) => [$row->getAttributes(), $row->locales->map(fn($text) => $text->getAttributes())->all()])->all();
        return [$rows($item->prices()), $rows($item->discounts()), $rows($item->media())];
    }

    public function test_an_item_can_not_change_or_take_prices_and_discounts_of_another(): void
    {
        $before = $this->saved($this->foreign);
        $this->save([
            'prices' => [['price' => 1, 'locales' => [['name' => 'Large', 'locale' => 'en']]] + $this->foreign->prices()->sole()->toArray()],
            'discounts' => [['amount' => 99] + $this->foreign->discounts()->with('locales')->sole()->toArray()],
        ]);
        $this->assertSame($before, $this->saved($this->foreign));
        // the item gets its own new ones
        $this->assertEquals([200, 1], $this->item->prices()->orderBy('id')->pluck('price')->all());
        $this->assertEquals([10, 99], $this->item->discounts()->orderBy('id')->pluck('amount')->all());
        $this->assertSame(['Large', 'Large'], $this->item->prices()->with('locales')->get()->flatMap->locales->pluck('name')->all());
    }

    public function test_an_item_can_not_change_or_take_media_of_another(): void
    {
        $before = $this->saved($this->foreign);
        try {
            $this->save(['media' => [['id' => $this->foreign->media()->sole()->id, 'src' => 'https://img.test/hacked.jpg']]]);
            $this->fail('The media of another item was accepted');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame($before, $this->saved($this->foreign));
    }

    public function test_new_rows_can_not_be_attached_to_another_item(): void
    {
        $before = $this->saved($this->foreign);
        $owner = fn($name) => ["{$name}_id" => $this->foreign->id, "{$name}_type" => Item::class];
        $this->save([
            'prices' => [['price' => 5] + $owner('priceable')],
            'discounts' => [['amount' => 5, 'type' => 'value'] + $owner('discountable')],
            'media' => [['src' => 'https://img.test/new.jpg'] + $owner('mediable')],
        ]);
        $this->assertSame($before, $this->saved($this->foreign));
        $this->assertSame([2, 2, 2], [$this->item->prices()->count(), $this->item->discounts()->count(), $this->item->media()->count()]);
    }

    public function test_own_rows_are_still_updated(): void
    {
        // the dashboard sends the saved rows back
        $this->save([
            'prices' => [['price' => 250] + $this->item->prices()->with('locales')->sole()->toArray()],
            'discounts' => [['amount' => 20] + $this->item->discounts()->with('locales')->sole()->toArray()],
            'media' => [['slug' => 'featured'] + $this->item->media()->sole()->toArray()],
        ]);
        $this->assertEquals([250, 20, 'featured'], [$this->item->prices()->sole()->price,
            $this->item->discounts()->sole()->amount, $this->item->media()->sole()->slug]);
        $this->assertSame([2, 2, 2], [Price::count(), Discount::count(), Media::count()]);
        $this->assertSame('Large', $this->item->prices()->sole()->locales()->sole()->name);
    }
}
