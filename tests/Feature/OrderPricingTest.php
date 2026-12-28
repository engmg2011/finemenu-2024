<?php

namespace Tests\Feature;

use App\Constants\ConfigurationConstants;
use App\Jobs\SendNewReservationNotification;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Holiday;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\User;
use App\Repository\Eloquent\ItemRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Needs the MySQL "testing" database. */
class OrderPricingTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_PRICES = ['subtotal_price' => 1, 'total_price' => 1];

    private User $user;
    private Business $business;
    private Branch $branch;
    private Menu $menu;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'log', 'responsecache.cache_store' => 'array']);
        Bus::fake([SendNewReservationNotification::class]);

        $this->user = User::create(['name' => 'Guest', 'email' => 'guest@example.com', 'password' => 'x']);
        Sanctum::actingAs($this->user);
        $this->createBusiness('restaurant');
    }

    private function createBusiness(string $type): void
    {
        $this->business = Business::create(['name' => $type, 'slug' => $type, 'type' => $type, 'user_id' => $this->user->id]);
        $this->menu = Menu::create(['slug' => $type, 'business_id' => $this->business->id, 'user_id' => $this->user->id]);
        $this->branch = Branch::create(['slug' => $type, 'business_id' => $this->business->id, 'menu_id' => $this->menu->id]);
    }

    private function item(array $prices = [['price' => 200]], array $itemable = []): Item
    {
        $category = Category::create(['user_id' => $this->user->id, 'menu_id' => $this->menu->id,
            'business_id' => $this->business->id]);
        return app(ItemRepository::class)->create(['category_id' => $category->id, 'itemable' => $itemable,
            'prices' => $prices]);
    }

    private function order(array ...$lines)
    {
        return $this->postJson("/api/webapp/business/{$this->business->id}/branches/{$this->branch->id}/orders",
            ['order_lines' => $lines]);
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame([0, 0], [Order::count(), OrderLine::count()]);
    }

    public function test_line_with_only_client_prices_is_refused(): void
    {
        $this->order(['item_id' => $this->item()->id] + self::CLIENT_PRICES)->assertStatus(400);
        $this->assertNothingCreated();
    }

    public function test_one_unpriced_line_refuses_the_whole_order(): void
    {
        $item = $this->item();
        $this->order(['item_id' => $item->id, 'price_id' => $item->prices[0]->id],
            ['item_id' => $item->id] + self::CLIENT_PRICES)->assertStatus(400);
        $this->assertNothingCreated();
    }

    public function test_item_without_prices_is_refused(): void
    {
        $item = $this->item([]);
        $this->order(['item_id' => $item->id])->assertStatus(400);
        $this->order(['item_id' => $item->id] + self::CLIENT_PRICES)->assertStatus(400);
        $this->assertNothingCreated();
    }

    public function test_holiday_without_a_reservation_is_refused(): void
    {
        $this->order(['item_id' => $this->item()->id, 'holiday_id' => 1] + self::CLIENT_PRICES)->assertStatus(400);
        $this->assertNothingCreated();
    }

    public function test_client_prices_are_ignored_when_a_price_is_chosen(): void
    {
        $item = $this->item();
        $this->order(['item_id' => $item->id, 'price_id' => $item->prices[0]->id] + self::CLIENT_PRICES)
            ->assertOk()->assertJson(['subtotal_price' => 200, 'total_price' => 200]);
    }

    public function test_normal_order_is_priced_by_count(): void
    {
        $item = $this->item([['price' => 200], ['price' => 30]]);
        $this->order(['item_id' => $item->id, 'price_id' => $item->prices[0]->id, 'count' => 2],
            ['item_id' => $item->id, 'price_id' => $item->prices[1]->id])
            ->assertOk()->assertJson(['subtotal_price' => 430, 'total_price' => 430]);
        $this->assertEquals([400, 30], OrderLine::orderBy('id')->pluck('total_price')->all());
    }

    public function test_reservations_keep_their_price_and_holiday_price(): void
    {
        $this->createBusiness('chalet');
        $this->business->setConfig(ConfigurationConstants::TIMEZONE, 'Asia/Kuwait');
        $item = $this->item([['price' => 200]], ['units' => 1, 'insurance' => 10]);
        $holiday = Holiday::create(['from' => '2027-02-10 11:00:00', 'to' => '2027-02-12 09:00:00',
            'user_id' => $this->user->id, 'business_id' => $this->business->id]);
        $item->holidays()->sync([$holiday->id => ['price' => 500]]);

        $this->order(['item_id' => $item->id, 'price_id' => $item->prices[0]->id,
            'reservation' => ['from' => '2027-01-06 14:00:00', 'to' => '2027-01-08 12:00:00']])
            ->assertOk()->assertJson(['total_price' => 210]);

        // 14:00 in Kuwait is 11:00 UTC, as the holiday is saved
        $this->order(['item_id' => $item->id, 'holiday_id' => $holiday->id,
                'reservation' => ['from' => '2027-02-10 14:00:00', 'to' => '2027-02-12 12:00:00']] + self::CLIENT_PRICES)
            ->assertOk()->assertJson(['total_price' => 510]);
    }
}
