<?php

namespace Tests\Feature;

use App\Constants\ConfigurationConstants;
use App\Jobs\SendNewReservationNotification;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Discount;
use App\Models\Holiday;
use App\Models\Item;
use App\Models\Locales;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Price;
use App\Models\User;
use App\Repository\Eloquent\ItemRepository;
use App\Repository\OrderRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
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
        return $this->postOrder(['order_lines' => $lines]);
    }

    private function postOrder(array $data, string $prefix = 'webapp/')
    {
        return $this->postJson("/api/{$prefix}business/{$this->business->id}/branches/{$this->branch->id}/orders", $data);
    }

    private function pricedLine(Item $item = null): array
    {
        $item ??= $this->item();
        return ['item_id' => $item->id, 'price_id' => $item->prices[0]->id];
    }

    private function allow(string $permission): void
    {
        Permission::findOrCreate($permission, 'web');
        $this->user->givePermissionTo($permission);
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

    /** @dataProvider orderLevelFields */
    public function test_customer_can_not_change_the_order_with(array $fields): void
    {
        $this->postOrder(['order_lines' => [$this->pricedLine()]] + $fields)
            ->assertOk()->assertJson(['total_price' => 200, 'paid' => false, 'status' => 'pending', 'discounts' => []]);
        $this->assertSame([0, 1], [Discount::count(), Price::count()]);
    }

    public static function orderLevelFields(): array
    {
        return [
            'discounts' => [['discounts' => [['amount' => 199, 'type' => 'value']]]],
            'addons' => [['addons' => [['amount' => 199, 'type' => 'value']]]],
            'prices' => [['prices' => [['price' => 1]]]],
            'paid' => [['paid' => true]],
            'status' => [['status' => 'delivered']],
        ];
    }

    /** @dataProvider bothCallers */
    public function test_existing_records_are_never_overwritten(bool $staff): void
    {
        if ($staff) $this->allow('branch.' . $this->branch->id);
        $item = $this->item([['price' => 200, 'locales' => [['name' => 'Large', 'locale' => 'en']]]]);
        $discount = $item->discounts()->create(['amount' => 5, 'type' => 'value', 'user_id' => $this->user->id]);
        $price = $item->prices[0];
        $locale = $price->locales()->sole();
        $before = [$price->fresh()->toArray(), $discount->fresh()->toArray(), $locale->fresh()->toArray()];

        $changed = [['id' => $discount->id, 'amount' => 1, 'type' => 'value']];
        $this->postOrder(['order_lines' => [$this->pricedLine($item)], 'discounts' => $changed, 'addons' => $changed,
            'prices' => [['id' => $price->id, 'price' => 1, 'locales' => [['id' => $locale->id, 'name' => 'Hacked']]]],
            'locales' => [['id' => $locale->id, 'name' => 'Order text', 'locale' => 'en']]])
            ->assertOk();
        $this->assertSame($before, [$price->fresh()->toArray(), $discount->fresh()->toArray(), $locale->fresh()->toArray()]);
        // Only staff can give the order its own text
        $this->assertSame($staff ? 1 : 0, Locales::where(['name' => 'Order text', 'localizable_type' => Order::class])->count());
    }

    public function test_customer_can_not_attach_text_to_another_record(): void
    {
        $item = $this->item();
        $before = Locales::count();
        $this->postOrder(['order_lines' => [$this->pricedLine($item)], 'locales' => [['name' => 'Hacked', 'locale' => 'en',
            'localizable_id' => $item->id, 'localizable_type' => Item::class]]])->assertOk();
        $this->assertSame([$before, 0], [Locales::count(), $item->locales()->count()]);
    }

    public static function bothCallers(): array
    {
        return ['customer' => [false], 'staff' => [true]];
    }

    /** @dataProvider staffPermissions */
    public function test_staff_can_create_paid_and_discounted_orders(string $permission): void
    {
        $this->allow(strtr($permission, ['{business}' => $this->business->id, '{branch}' => $this->branch->id]));
        $this->user->update(['business_id' => $this->business->id]);
        Role::findOrCreate('cashier', 'web');
        $this->user->assignRole('cashier');

        $this->postOrder(['order_lines' => [$this->pricedLine()], 'paid' => true, 'status' => 'accepted',
            'discounts' => [['amount' => 50, 'type' => 'value']]], '')
            ->assertOk()->assertJson(['total_price' => 150, 'subtotal_price' => 200, 'paid' => true, 'status' => 'accepted']);
    }

    public static function staffPermissions(): array
    {
        return ['owner' => ['business.{business}'], 'branch' => ['branch.{branch}'],
            'orders only' => ['branch.{branch}.orders.create']];
    }

    public function test_dashboard_route_does_not_replace_the_permission(): void
    {
        $this->user->update(['business_id' => $this->business->id]);
        $order = ['order_lines' => [$this->pricedLine()], 'paid' => true,
            'discounts' => [['amount' => 199, 'type' => 'value']]];
        foreach (explode('|', businessRoles()) as $role)
            Role::findOrCreate($role, 'web');
        $this->postOrder($order, '')->assertForbidden();

        // A role isn't enough, nor is a permission of another branch or for another action
        $this->user->assignRole('cashier');
        $this->allow('branch.' . ($this->branch->id + 1));
        $this->allow('branch.' . $this->branch->id . '.orders.read');
        $this->postOrder($order, '')->assertOk()->assertJson(['total_price' => 200, 'paid' => false]);
    }

    /** @dataProvider wrongCounts */
    public function test_wrong_count_is_refused($count): void
    {
        $this->order(['count' => $count] + $this->pricedLine())->assertStatus(422);
        $this->assertNothingCreated();
    }

    public static function wrongCounts(): array
    {
        return ['negative' => [-5], 'zero' => [0], 'fraction' => [0.4], 'above one' => [1.5], 'text' => ['two'], 'list' => [[2]]];
    }

    public function test_missing_null_and_text_counts_still_work(): void
    {
        $line = $this->pricedLine();
        $this->order($line, ['count' => null] + $line, ['count' => '3'] + $line)
            ->assertOk()->assertJson(['total_price' => 1000]);
    }

    /** The diet plan code calls the repository itself, with a paid order it built */
    public function test_orders_created_by_our_own_code_stay_paid(): void
    {
        request()->setRouteResolver(fn() => (new Route('POST', '{businessId}/{branchId}', fn() => null))
            ->bind(Request::create("/{$this->business->id}/{$this->branch->id}", 'POST')));
        $order = app(OrderRepositoryInterface::class)->create(['business_id' => $this->business->id,
            'branch_id' => $this->branch->id, 'paid' => true, 'order_lines' => [['count' => 1] + $this->pricedLine()]]);
        $this->assertEquals([200, 1], [$order->total_price, $order->paid]);
    }
}
