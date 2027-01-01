<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Locales;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Price;
use App\Models\User;
use App\Repository\Eloquent\ItemRepository;
use App\Repository\Eloquent\LocaleRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Saved texts (locales) always belong to the record being saved. Needs the MySQL "testing" database. */
class TextOwnerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Item $item;
    private Item $foreign;
    private Locales $foreignText;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'log', 'responsecache.cache_store' => 'array']);
        $this->user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']);
        Sanctum::actingAs($this->user);

        $this->item = $this->item('mine');
        $this->foreign = $this->item('other');
        $this->foreign->locales()->create(['name' => 'Burger', 'locale' => 'en']);
        $this->foreignText = $this->foreign->locales()->sole();
    }

    private function item(string $slug): Item
    {
        $business = Business::create(['name' => $slug, 'slug' => $slug, 'type' => 'restaurant', 'user_id' => $this->user->id]);
        $menu = Menu::create(['slug' => $slug, 'business_id' => $business->id, 'user_id' => $this->user->id]);
        Branch::create(['slug' => $slug, 'business_id' => $business->id, 'menu_id' => $menu->id]);
        $category = Category::create(['user_id' => $this->user->id, 'menu_id' => $menu->id, 'business_id' => $business->id]);
        return app(ItemRepository::class)->create(['category_id' => $category->id, 'prices' => [['price' => 200]]]);
    }

    /** The other business's item still has its one text, unchanged. */
    private function assertForeignTextUntouched(): void
    {
        $this->assertSame([$this->foreignText->getAttributes()],
            $this->foreign->locales()->get()->map(fn($text) => $text->getAttributes())->all());
    }

    private function assertWrongData(callable $save): void
    {
        try {
            $save();
            $this->fail('A text id of another record was accepted');
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatusCode());
        }
    }

    private function aimedAtForeign(string $name): array
    {
        return ['name' => $name, 'locale' => 'en', 'localizable_id' => $this->foreign->id, 'localizable_type' => Item::class];
    }

    public function test_staff_orders_can_not_attach_text_to_another_business(): void
    {
        $branch = Branch::where('slug', 'mine')->sole();
        Permission::findOrCreate("branch.$branch->id.orders.create", 'web');
        $this->user->givePermissionTo("branch.$branch->id.orders.create");

        $this->postJson("/api/webapp/business/$branch->business_id/branches/$branch->id/orders", [
            'order_lines' => [['item_id' => $this->item->id, 'price_id' => $this->item->prices[0]->id]],
            'locales' => [$this->aimedAtForeign('Order')],
            'prices' => [['price' => 1, 'locales' => [$this->aimedAtForeign('Price')]]],
            'discounts' => [['amount' => 1, 'type' => 'value', 'locales' => [$this->aimedAtForeign('Discount')]]],
            'addons' => [['amount' => 1, 'type' => 'value', 'locales' => [$this->aimedAtForeign('Addon')]]],
        ])->assertOk();

        $this->assertForeignTextUntouched();
        $order = Order::with('locales', 'prices.locales', 'discounts.locales')->sole();
        $this->assertSame(['Order'], $order->locales->pluck('name')->all());
        $this->assertSame(['Price'], $order->prices->flatMap->locales->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['Discount', 'Addon'], $order->discounts->flatMap->locales->pluck('name')->all());
    }

    public function test_saving_an_item_can_not_take_or_rename_the_text_of_another(): void
    {
        // the wrong id is last, and still nothing is saved
        $this->assertWrongData(fn() => app(ItemRepository::class)->updateModel($this->item->id, ['locales' => [
            $this->aimedAtForeign('New'), ['id' => $this->foreignText->id, 'name' => 'Taken', 'locale' => 'en']]]));
        $this->assertForeignTextUntouched();
        $this->assertSame(0, $this->item->locales()->count());

        // without an id it is a new text of this item
        app(ItemRepository::class)->updateModel($this->item->id, ['locales' => [$this->aimedAtForeign('New')]]);
        $this->assertForeignTextUntouched();
        $this->assertSame(['New'], $this->item->locales()->pluck('name')->all());
    }

    public function test_the_same_id_of_another_type_of_record_is_not_its_own(): void
    {
        $price = Price::create(['price' => 1, 'user_id' => $this->user->id, 'priceable_id' => $this->item->id, 'priceable_type' => Item::class]);
        $price->forceFill(['id' => $this->foreign->id + 1000])->save();
        Locales::whereKey($this->foreignText->id)->update(['localizable_id' => $price->id]);
        $this->assertWrongData(fn() => app(LocaleRepository::class)->setLocales($price, [['id' => $this->foreignText->id, 'name' => 'Taken']]));
        $this->assertSame('Burger', $this->foreignText->fresh()->name);
    }

    public function test_own_text_is_still_created_and_updated(): void
    {
        $save = fn(array $texts) => app(ItemRepository::class)->updateModel($this->item->id, ['locales' => $texts]);
        $save([['name' => 'Pizza', 'locale' => 'en', 'description' => 'Hot'], ['id' => null, 'name' => 'بيتزا', 'locale' => 'ar']]);
        $texts = $this->item->locales()->orderBy('id')->get();
        $this->assertSame(['Pizza', 'بيتزا'], $texts->pluck('name')->all());

        // the dashboard sends the saved texts back
        $save([['name' => 'Margherita'] + $texts[0]->toArray(), $texts[1]->toArray()]);
        $this->assertSame([[$texts[0]->id, 'Margherita', 'en', 'Hot'], [$texts[1]->id, 'بيتزا', 'ar', '']],
            $this->item->locales()->orderBy('id')->get()->map(fn($t) => [$t->id, $t->name, $t->locale, $t->description])->all());
    }
}
