<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Menu;
use App\Models\User;
use App\Repository\Eloquent\ItemRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Middleware\RoleMiddleware;
use Tests\TestCase;

/** Editing a price of an item replaces its text instead of adding another one in the same language. */
class PriceTextTest extends TestCase
{
    use RefreshDatabase;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RoleMiddleware::class);
        config(['broadcasting.default' => 'log', 'responsecache.cache_store' => 'array']);
        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']);
        Sanctum::actingAs($user);
        $business = Business::create(['name' => 'mine', 'slug' => 'mine', 'type' => 'restaurant', 'user_id' => $user->id]);
        $user->forceFill(['business_id' => $business->id])->save();
        $menu = Menu::create(['slug' => 'mine', 'business_id' => $business->id, 'user_id' => $user->id]);
        Branch::create(['slug' => 'mine', 'business_id' => $business->id, 'menu_id' => $menu->id]);
        $category = Category::create(['user_id' => $user->id, 'menu_id' => $menu->id, 'business_id' => $business->id]);
        $this->item = app(ItemRepository::class)->create(['category_id' => $category->id, 'prices' => [
            ['price' => 10, 'locales' => [['name' => 'Small', 'locale' => 'en', 'description' => 'One person'], ['name' => 'صغير', 'locale' => 'ar']]],
            ['price' => 20, 'locales' => [['name' => 'Large', 'locale' => 'en']]],
        ]]);
    }

    /** Saves the first price with these texts and returns its texts in the response. */
    private function save(array $locales): array
    {
        $price = $this->item->prices[0];
        $saved = app(ItemRepository::class)->updateModel($this->item->id, ['prices' => [['id' => $price->id, 'price' => 15, 'locales' => $locales]]]);
        $this->assertSame([15.0, 20.0], $saved->prices->sortBy('id')->pluck('price')->values()->all());
        $this->assertSame(['Large'], $saved->prices->firstWhere('price', 20)->locales->pluck('name')->all());
        return $saved->prices->firstWhere('id', $price->id)->locales->sortBy('id')
            ->map(fn($text) => [$text->locale, $text->name, $text->description])->values()->all();
    }

    public function test_a_text_sent_without_its_id_replaces_the_one_in_the_same_language(): void
    {
        $expected = [['en', 'Medium', 'One person'], ['ar', 'وسط', null]];
        foreach ([1, 2] as $time)
            $this->assertEquals($expected, $this->save([['name' => 'Medium', 'locale' => 'en'], ['id' => null, 'name' => 'وسط', 'locale' => 'ar']]));
    }

    public function test_a_language_that_is_not_sent_stays_and_a_new_one_is_added(): void
    {
        $this->assertEquals([['en', 'Small', 'One person'], ['ar', 'صغير', null], ['fr', 'Petit', null]],
            $this->save([['name' => 'Petit', 'locale' => 'fr']]));
    }

    public function test_texts_left_by_earlier_saves_are_removed(): void
    {
        $this->item->prices[0]->locales()->create(['name' => 'Old copy', 'locale' => 'en']);
        $texts = $this->save([['name' => 'Medium', 'locale' => 'en'], ['name' => 'وسط', 'locale' => 'ar']]);
        $this->assertEqualsCanonicalizing(['Medium', 'وسط'], array_column($texts, 1));
    }

    public function test_a_text_id_of_another_price_is_refused_and_nothing_is_saved(): void
    {
        [$price, $other] = $this->item->prices;
        $response = $this->postJson("/api/business/{$this->item->category->business_id}/items/{$this->item->id}", ['sort' => 7, 'prices' => [
            ['id' => $price->id, 'price' => 99, 'locales' => [['name' => 'Medium', 'locale' => 'en']]],
            ['id' => $price->id, 'price' => 99, 'locales' => [['id' => $other->locales[0]->id, 'name' => 'Taken', 'locale' => 'en']]],
        ]]);
        $response->assertStatus(400);
        $this->assertStringContainsString("locale ids don't belong", $response->json('message'));
        $item = Item::with('prices.locales')->find($this->item->id);
        $this->assertNotEquals(7, $item->sort);
        $this->assertEquals([10, 20], $item->prices->sortBy('id')->pluck('price')->values()->all());
        $this->assertSame(['Small', 'صغير', 'Large'], $item->prices->flatMap->locales->sortBy('id')->pluck('name')->values()->all());
    }
}
