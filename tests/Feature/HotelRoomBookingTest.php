<?php

namespace Tests\Feature;

use App\Constants\ConfigurationConstants;
use App\Events\NewOrder;
use App\Http\Controllers\PaymentController;
use App\Jobs\SendNewReservationNotification;
use App\Jobs\SendUpdateReservationNotification;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Holiday;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Items\Hotel\HotelRoom;
use App\Models\Items\Hotel\HotelService;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Repository\Eloquent\CouponRepository;
use App\Repository\Eloquent\InvoiceRepository;
use App\Repository\Eloquent\ItemRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Needs the MySQL "testing" database. January 6, 2027 is a Wednesday. */
class HotelRoomBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Business $business;
    private Branch $branch;
    private Menu $menu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-04 09:00:00'); // the stays below must not be in the past
        config(['broadcasting.default' => 'log', 'responsecache.cache_store' => 'array']);
        Bus::fake([SendNewReservationNotification::class, SendUpdateReservationNotification::class]);

        $this->user = User::create(['name' => 'Guest', 'email' => 'guest@example.com', 'password' => 'x']);
        Sanctum::actingAs($this->user);
        $this->createBusiness('hotel');
    }

    private function createBusiness(string $type, ?string $slug = null): void
    {
        $slug ??= $type;
        $this->business = Business::create(['name' => $type, 'slug' => $slug, 'type' => $type, 'user_id' => $this->user->id]);
        $this->business->setConfig(ConfigurationConstants::TIMEZONE, 'Asia/Kuwait');
        $this->menu = Menu::create(['slug' => $slug, 'business_id' => $this->business->id, 'user_id' => $this->user->id]);
        $this->branch = Branch::create(['slug' => $slug, 'business_id' => $this->business->id, 'menu_id' => $this->menu->id]);
        $this->branch->locales()->create(['name' => 'Main branch', 'locale' => 'en']);
    }

    private function item(array $itemable = [], array $prices = null, ?string $itemableType = 'HotelRoom'): Item
    {
        $category = Category::create(['user_id' => $this->user->id, 'menu_id' => $this->menu->id,
            'business_id' => $this->business->id, 'itemable_type' => $itemableType]);
        return app(ItemRepository::class)->create(['category_id' => $category->id, 'itemable' => $itemable,
            'prices' => $prices ?? [['price' => 40, 'day_type' => 'weekday'], ['price' => 60, 'day_type' => 'weekend']]]);
    }

    private function url(string $path): string
    {
        return "/api/webapp/business/{$this->business->id}/branches/{$this->branch->id}/$path";
    }

    private function line(Item $item, string $from, string $to, array $reservation = [], array $line = []): array
    {
        return $line + ['item_id' => $item->id,
                'reservation' => $reservation + ['from' => "$from 14:00:00", 'to' => "$to 12:00:00"]];
    }

    private function order(array ...$lines)
    {
        return $this->postJson($this->url('orders'), ['order_lines' => $lines, 'invoice' => ['payment_type' => 'cash']]);
    }

    private function quote(Item $item, string $from, string $to)
    {
        return $this->getJson($this->url("hotel-rooms/$item->id/quote?from=$from&to=$to"));
    }

    public function test_room_is_created_with_its_units_and_can_be_updated(): void
    {
        $item = $this->item(['units' => 0, 'max_guests' => 2]);
        $this->assertInstanceOf(HotelRoom::class, $item->itemable);
        $this->assertSame(1, $item->itemable->units);

        $updated = app(ItemRepository::class)->updateModel($item->id, ['itemable' => ['units' => 3]]);
        $this->assertSame([$item->itemable->id, 3, 2],
            [$updated->itemable->id, $updated->itemable->units, $updated->itemable->max_guests]);
    }

    public function test_weekend_nights_are_priced_differently_and_checkout_day_is_free(): void
    {
        $this->quote($this->item(['insurance' => 20]), '2027-01-06', '2027-01-09')->assertOk()->assertJson([
            'available' => true, 'nights_total' => 160, 'insurance' => 20, 'total' => 180,
            'nights' => [['date' => '2027-01-06', 'type' => 'weekday', 'price' => 40],
                ['date' => '2027-01-07', 'type' => 'weekend', 'price' => 60],
                ['date' => '2027-01-08', 'type' => 'weekend', 'price' => 60]]])->assertJsonCount(3, 'nights');
    }

    public function test_business_can_change_its_weekend(): void
    {
        $this->business->setConfig(ConfigurationConstants::HOTEL_WEEKEND_NIGHTS, '5, 6');
        $this->quote($this->item(), '2027-01-06', '2027-01-09')->assertJson(['nights_total' => 140]);
    }

    public function test_holiday_price_replaces_only_the_nights_it_covers(): void
    {
        $item = $this->item();
        $holiday = Holiday::create(['from' => '2027-01-07 11:00:00', 'to' => '2027-01-08 09:00:00',
            'user_id' => $this->user->id, 'business_id' => $this->business->id]);
        $item->holidays()->sync([$holiday->id => ['price' => 100]]);

        $this->quote($item, '2027-01-06', '2027-01-09')->assertJson(['nights_total' => 200]);
        $this->order($this->line($item, '2027-01-06', '2027-01-09'))->assertOk()->assertJson(['total_price' => 200]);
    }

    public function test_price_without_day_type_is_used_for_any_day(): void
    {
        $this->quote($this->item([], [['price' => 50]]), '2027-01-06', '2027-01-08')->assertJson(['nights_total' => 100]);
        $unpriced = $this->item([], [['price' => 40, 'day_type' => 'weekday']]);
        $this->quote($unpriced, '2027-01-06', '2027-01-08')->assertJson(['available' => false, 'total' => null]);
        $this->order($this->line($unpriced, '2027-01-06', '2027-01-08'))->assertStatus(422);
    }

    public function test_order_is_priced_by_the_server_and_invoiced_with_insurance(): void
    {
        $item = $this->item(['insurance' => 20]);
        $orderId = $this->order($this->line($item, '2027-01-06', '2027-01-09', [],
            ['total_price' => 1, 'subtotal_price' => 1, 'count' => 5, 'price_id' => $item->prices[0]->id]))
            ->assertOk()->assertJson(['total_price' => 180, 'refund_amount' => 20])->json('id');

        $reservation = Reservation::where('order_id', $orderId)->sole();
        $this->assertSame('2027-01-06 11:00:00', $reservation->from);
        $this->assertEquals([40, 60, 60], array_column($reservation->data['nights'], 'price'));
        $this->assertEquals([180, 160], [$reservation->data['total_price'], $reservation->data['rent_total']]);

        $invoices = Invoice::where('order_id', $orderId)->orderBy('id')->get();
        $this->assertEquals([['credit', 180, $reservation->id], ['debit', 20, $reservation->id]],
            $invoices->map(fn($i) => [$i->type, (float)$i->amount, $i->reservation_id])->all());
    }

    public function test_units_are_assigned_until_the_room_is_full(): void
    {
        $item = $this->item(['units' => 2]);
        $this->order($this->line($item, '2027-01-06', '2027-01-09', ['unit' => 2]))->assertOk();
        $this->order($this->line($item, '2027-01-07', '2027-01-08', ['unit' => 2]))->assertStatus(400);
        $this->order($this->line($item, '2027-01-07', '2027-01-08', ['unit' => 3]))->assertStatus(400);
        $this->order($this->line($item, '2027-01-07', '2027-01-08'))->assertOk();
        $this->order($this->line($item, '2027-01-07', '2027-01-08'))->assertStatus(400);

        $this->assertSame([2, 1], Reservation::orderBy('id')->pluck('unit')->all());
        $this->assertSame(2, Order::count());
        $this->quote($item, '2027-01-07', '2027-01-08')->assertJson(['available' => false, 'free_units' => []]);
    }

    public function test_room_can_be_booked_from_the_checkout_day(): void
    {
        $item = $this->item();
        $this->order($this->line($item, '2027-01-06', '2027-01-08'))->assertOk();
        $this->order($this->line($item, '2027-01-08', '2027-01-09'))->assertOk();
        $this->order($this->line($item, '2027-01-05', '2027-01-06'))->assertOk();
        $this->order($this->line($item, '2027-01-07', '2027-01-09'))->assertStatus(400);
    }

    public function test_invalid_stays_are_refused(): void
    {
        $item = $this->item(['units' => 5]);
        $this->order(['item_id' => $item->id, 'total_price' => 1, 'subtotal_price' => 1])->assertStatus(422);
        $this->order($this->line($item, '2027-01-06', '2027-01-06'))->assertStatus(422);
        $this->order($this->line($item, '2027-01-06', '2029-01-06'))->assertStatus(422);
        $this->order($this->line($item, '2027-01-06', '2027-01-07'), $this->line($item, '2027-01-06', '2027-01-07'))
            ->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_a_stay_can_not_start_before_today(): void
    {
        $item = $this->item();
        $this->travelTo('2027-01-06 20:30:00'); // 23:30 in Kuwait, still January 6
        $this->quote($item, '2027-01-06', '2027-01-07')->assertOk()->assertJson(['available' => true]);
        $this->travelTo('2027-01-06 21:30:00'); // 00:30 in Kuwait, January 7
        $this->quote($item, '2027-01-06', '2027-01-08')->assertStatus(422);
        $this->getJson($this->url('hotel-rooms/available?from=2027-01-06&to=2027-01-08'))->assertStatus(422);
        $this->order($this->line($item, '2027-01-06', '2027-01-08'))->assertStatus(422);
        $this->assertSame(0, Order::count());
        $this->order($this->line($item, '2027-01-07', '2027-01-08'))->assertOk();
    }

    public function test_staff_can_change_a_stay_that_has_started(): void
    {
        $reservation = $this->book();
        $this->travelTo('2027-01-08 09:00:00');
        $this->changeDates($reservation, '2027-01-06', '2027-01-10')->assertOk();
        $this->assertInvoices(['credit 220 pending', 'debit 20 pending'], $reservation);
    }

    public function test_rooms_of_another_hotel_can_not_be_seen_or_booked(): void
    {
        $foreign = $this->item();
        $this->createBusiness('hotel', 'second-hotel');
        $this->quote($foreign, '2027-01-06', '2027-01-08')->assertNotFound();
        $this->getJson($this->url('hotel-rooms/available?from=2027-01-06&to=2027-01-08'))->assertOk()->assertJsonCount(0, 'data');
        $this->assertGreaterThanOrEqual(400, $this->order($this->line($foreign, '2027-01-06', '2027-01-08'))->status());
        $this->assertSame([0, 0], [Order::withoutGlobalScopes()->count(), Reservation::withoutGlobalScopes()->count()]);
    }

    public function test_available_lists_only_free_rooms_of_the_branch(): void
    {
        $booked = $this->item();
        $free = $this->item();
        $this->order($this->line($booked, '2027-01-06', '2027-01-08'))->assertOk();
        $rooms = $this->getJson($this->url('hotel-rooms/available?from=2027-01-07&to=2027-01-08'))->assertOk();
        $this->assertSame([$free->id], $rooms->json('data.*.item.id'));
    }

    public function test_dashboard_changes_keep_the_unit_and_check_the_dates(): void
    {
        $item = $this->item(['units' => 2]);
        $this->order($this->line($item, '2027-01-06', '2027-01-08', ['unit' => 2]))->assertOk();
        $this->order($this->line($item, '2027-01-08', '2027-01-10', ['unit' => 2]))->assertOk();
        $first = Reservation::orderBy('id')->first();
        $url = $this->staffUrl($first);

        $item->prices()->update(['price' => 99]);
        $this->postJson($url, ['notes' => ['late']])->assertOk();
        $this->assertSame(2, $first->fresh()->unit);
        $this->assertEquals([40, 60], array_column($first->fresh()->data['nights'], 'price'));

        $this->postJson($url, ['from' => '2027-01-06 14:00:00', 'to' => '2027-01-09 12:00:00'])->assertStatus(400);
        $this->postJson($url, ['from' => '2027-01-05 14:00:00', 'to' => '2027-01-08 12:00:00'])->assertOk();
        $this->assertCount(3, $first->fresh()->data['nights']);

        $this->postJson($url, ['status' => 'canceled'])->assertOk();
        $this->order($this->line($item, '2027-01-06', '2027-01-08', ['unit' => 2]))->assertOk();
        $this->postJson($url, ['status' => 'pending'])->assertStatus(400);
    }

    /** Lets the user manage bookings, returns the dashboard url of this one. */
    private function staffUrl(Reservation $reservation): string
    {
        $this->user->update(['business_id' => $this->business->id]);
        $this->withoutMiddleware(\Spatie\Permission\Middleware\RoleMiddleware::class);
        $branch = "branch.{$this->branch->id}";
        foreach ([$branch, "$branch.reservations.create", "$branch.reservations.update", "$branch.invoices.create"] as $permission) {
            Permission::findOrCreate($permission, 'web');
            $this->user->givePermissionTo($permission);
        }
        return "/api/business/{$this->business->id}/branches/{$this->branch->id}/reservations/$reservation->id";
    }

    private function book(array $itemable = ['insurance' => 20], array $extra = []): Reservation
    {
        $line = $this->line($this->item($itemable), '2027-01-06', '2027-01-09');
        $id = $this->postJson($this->url('orders'),
            $extra + ['order_lines' => [$line], 'invoice' => ['payment_type' => 'cash']])->assertOk()->json('id');
        return Reservation::where('order_id', $id)->sole();
    }

    private function changeDates(Reservation $reservation, string $from, string $to, array $data = [])
    {
        return $this->postJson($this->staffUrl($reservation), $data + ['from' => "$from 14:00:00", 'to' => "$to 12:00:00"]);
    }

    private function assertInvoices(array $expected, Reservation $reservation): void
    {
        $this->assertEquals($expected, Invoice::where('order_id', $reservation->order_id)->orderBy('id')->get()
            ->map(fn($i) => "$i->type $i->amount $i->status")->all());
    }

    public function test_changing_dates_updates_the_unpaid_invoice(): void
    {
        $reservation = $this->book();
        $reservation->reservable->prices()->update(['price' => 99]);

        // booked nights keep their price (40 + 60 + 60), the new night has today's price;
        // the dashboard sends the old invoices back with the booking
        $invoices = Invoice::where('order_id', $reservation->order_id)->get(['id', 'amount', 'type', 'status'])->toArray();
        $this->changeDates($reservation, '2027-01-06', '2027-01-10', ['invoices' => $invoices, 'data' => $reservation->data])
            ->assertOk();
        $this->assertInvoices(['credit 279 pending', 'debit 20 pending'], $reservation);
        $order = Order::with('orderLines')->find($reservation->order_id);
        $this->assertEquals([279, 279, 20, 279, 279], [$order->total_price, $order->subtotal_price, $order->refund_amount,
            $order->orderLines[0]->total_price, $order->orderLines[0]->data['total_price']]);
        $data = $reservation->fresh()->data;
        $this->assertEquals([40, 60, 60, 99], array_column($data['nights'], 'price'));
        $this->assertEquals([279, 279, 259], [$data['subtotal_price'], $data['total_price'], $data['rent_total']]);

        $this->changeDates($reservation, '2027-01-06', '2027-01-08')->assertOk();
        $this->assertInvoices(['credit 120 pending', 'debit 20 pending'], $reservation);

        // same nights, other hours: nothing to pay
        $this->postJson($this->staffUrl($reservation), ['from' => '2027-01-06 16:00:00', 'to' => '2027-01-08 10:00:00'])->assertOk();
        $this->assertInvoices(['credit 120 pending', 'debit 20 pending'], $reservation);
    }

    public function test_changing_dates_of_a_paid_booking_adds_an_invoice_or_a_refund(): void
    {
        $reservation = $this->book();
        app(InvoiceRepository::class)->update(Invoice::where('type', 'credit')->sole()->id, ['status' => 'paid']);

        $this->changeDates($reservation, '2027-01-06', '2027-01-08')->assertOk();
        $this->assertInvoices(['credit 180 paid', 'debit 20 pending', 'debit 60 pending'], $reservation);
        $this->assertEquals([120, 80], [$reservation->order->total_price, $reservation->order->refund_amount]);
        $this->assertEquals(100, $reservation->fresh()->data['rent_total']);

        // the refund has its own line, apart from the insurance
        $page = '/invoices/' . Invoice::where('type', 'credit')->sole()->reference_id;
        $text = preg_replace('/\s+/', ' ', strip_tags($this->get($page)->assertOk()->getContent()));
        $this->assertStringContainsString('Total Rent : 100 KWD Insurance : 20 KWD Refund for removed nights : 60 KWD', $text);
        $this->assertStringContainsString('Refundable after checkout', $text);
        $this->assertSame(2, substr_count($text, 'Refund for removed nights'));
        $this->get("$page?lang=ar")->assertOk()->assertSee('استرداد قيمة الليالي الملغاة');

        // 40 is added: the refund shrinks, then disappears, then the guest owes the rest
        $this->changeDates($reservation, '2027-01-05', '2027-01-08')->assertOk();
        $this->assertInvoices(['credit 180 paid', 'debit 20 pending', 'debit 20 pending'], $reservation);
        $this->changeDates($reservation, '2027-01-05', '2027-01-09')->assertOk();
        $this->assertInvoices(['credit 180 paid', 'debit 20 pending', 'debit 0 canceled', 'credit 40 pending'], $reservation);
        $this->assertEquals([220, 20], [$reservation->order->fresh()->total_price, $reservation->order->fresh()->refund_amount]);
        $fresh = $reservation->fresh();
        $this->assertSame(['completed', 'partially_paid'], [$fresh->status, $fresh->payment_status]);
        $extra = Invoice::orderByDesc('id')->first();
        $this->assertSame([$reservation->id, $this->user->id, $this->branch->id, 'cash'],
            [$extra->reservation_id, $extra->invoice_for_id, $extra->branch_id, $extra->payment_type]);
        $this->get("/invoices/$extra->reference_id")->assertOk()->assertDontSee('Refund for removed nights');
    }

    public function test_an_amount_set_by_staff_with_the_new_dates_is_kept(): void
    {
        $reservation = $this->book();
        $credit = Invoice::where('type', 'credit')->sole();
        $this->changeDates($reservation, '2027-01-06', '2027-01-08', ['invoices' => [['id' => $credit->id, 'amount' => 100]]])
            ->assertOk();
        $this->assertInvoices(['credit 100 pending', 'debit 20 pending'], $reservation);

        // a later change starts from the amount staff agreed
        $this->changeDates($reservation, '2027-01-06', '2027-01-09')->assertOk();
        $this->assertInvoices(['credit 160 pending', 'debit 20 pending'], $reservation);
    }

    public function test_discounts_follow_the_new_dates(): void
    {
        app(CouponRepository::class)->createModel(['code' => 'TEN', 'discount_type' => 'percentage', 'discount_value' => 10,
            'usage_type' => 'single', 'is_active' => true, 'usage_start_date' => '2020-01-01', 'usage_end_date' => '2040-01-01', 'business_id' => $this->business->id]);
        $reservation = $this->book(['insurance' => 20], ['coupon_code' => 'TEN']);
        $this->assertInvoices(['credit 164 pending', 'debit 20 pending'], $reservation);

        $this->changeDates($reservation, '2027-01-06', '2027-01-08')->assertOk();
        $this->assertInvoices(['credit 110 pending', 'debit 20 pending'], $reservation);
        $order = $reservation->order;
        $this->assertEquals([110, 10, 10], [$order->total_price, $order->discount_amount, $order->coupon_data['discount_amount']]);

        // a discount of the room itself
        $line = $this->line($room = $this->item(), '2027-01-06', '2027-01-09');
        $room->discounts()->create(['amount' => 50, 'type' => 'percentage', 'user_id' => $this->user->id]);
        $discounted = Reservation::where('order_id', $this->order($line)->assertOk()->json('id'))->sole();
        $this->assertInvoices(['credit 80 pending'], $discounted);
        $this->changeDates($discounted, '2027-01-06', '2027-01-08')->assertOk();
        $this->assertInvoices(['credit 50 pending'], $discounted);
    }

    public function test_changing_dates_keeps_the_other_items_of_the_order(): void
    {
        $orderId = $this->mixedOrder()->json('id');
        [$room, $cleaning] = Reservation::where('order_id', $orderId)->orderBy('id')->get()->all();
        $this->changeDates($room, '2027-01-06', '2027-01-08')->assertOk();
        $this->assertInvoices(['credit 131 pending', 'debit 20 pending'], $room);
        $this->changeDates($cleaning, '2027-01-06', '2027-01-07')->assertOk();
        $this->assertInvoices(['credit 131 pending', 'debit 20 pending'], $room);
    }

    public function test_refused_dates_change_nothing(): void
    {
        $reservation = $this->book();
        $reservation->reservable->prices()->where('day_type', 'weekday')->delete();
        $this->changeDates($reservation, '2027-01-06', '2027-01-10')->assertStatus(422);
        $this->assertInvoices(['credit 180 pending', 'debit 20 pending'], $reservation);
        $this->assertSame($reservation->to, $reservation->fresh()->to);
    }

    public function test_dates_changed_while_canceled_are_charged_when_the_booking_is_restored(): void
    {
        $reservation = $this->book();
        $this->changeDates($reservation, '2027-01-06', '2027-01-08', ['status' => 'canceled', 'data' => ['nights' => []]])->assertOk();
        $this->assertInvoices(['credit 180 pending', 'debit 20 pending'], $reservation);
        $this->postJson($this->staffUrl($reservation), ['status' => 'pending'])->assertOk();
        $this->assertInvoices(['credit 120 pending', 'debit 20 pending'], $reservation);
    }

    public function test_bookings_made_by_staff_keep_their_invoices(): void
    {
        $item = $this->item();
        $reservation = $this->book();
        $url = dirname($this->staffUrl($reservation));
        $id = $this->postJson($url, ['reservable_id' => $item->id, 'reservable_type' => Item::class, 'from' => '2027-02-01 14:00:00',
            'to' => '2027-02-03 12:00:00', 'invoices' => [['amount' => 70, 'type' => 'credit', 'status' => 'pending', 'payment_type' => 'cash']]])
            ->assertOk()->json('id');
        $this->changeDates(Reservation::find($id), '2027-02-01', '2027-02-05')->assertOk();
        $this->assertEquals([70], Invoice::where('reservation_id', $id)->pluck('amount')->all());
    }

    /** A room for 3 nights (160 + insurance 20), a cleaning visit (5) and 2 meals (3 each), the room sent last. */
    private function mixedOrder()
    {
        [$service, $meal, $room] = [$this->service(5), $this->item([], [['price' => 3]], null), $this->item(['insurance' => 20])];
        return $this->order(
            $this->line($service, '2027-01-07', '2027-01-08', [], ['price_id' => $service->prices[0]->id]),
            ['item_id' => $meal->id, 'price_id' => $meal->prices[0]->id, 'count' => 2],
            $this->line($room, '2027-01-06', '2027-01-09'));
    }

    private function service(float $price, array $itemable = []): Item
    {
        $category = Category::create(['user_id' => $this->user->id, 'menu_id' => $this->menu->id,
            'business_id' => $this->business->id, 'type' => 'service']);
        return app(ItemRepository::class)->create(['category_id' => $category->id, 'itemable' => $itemable, 'prices' => [['price' => $price]]]);
    }

    private function orderService(Item $service, string $from, array $line = [])
    {
        return $this->order($line + ['item_id' => $service->id, 'price_id' => $service->prices[0]->id,
                'reservation' => ['from' => "2027-01-06 $from:00", 'to' => '2027-01-06 23:00:00']]);
    }

    private function check(Item $item, string $from, string $to, array $data = [])
    {
        return $this->postJson($this->url('reservations/check'), ['reservable_id' => $item->id, 'from' => $from, 'to' => $to] + $data);
    }

    private function checkService(Item $service, string $from): int
    {
        return $this->check($service, "2027-01-06 $from:00", '2027-01-06 23:00:00')->status();
    }

    public function test_check_follows_the_rules_of_a_stay(): void
    {
        $room = $this->item(['units' => 2]);
        $this->check($room, '2027-01-06 14:00:00', '2027-01-08 12:00:00')->assertOk()->assertExactJson([true]);
        $this->order($this->line($room, '2027-01-06', '2027-01-08', ['unit' => 1]))->assertOk();
        $this->check($room, '2027-01-06 14:00:00', '2027-01-08 12:00:00')->assertOk();
        $this->check($room, '2027-01-06 14:00:00', '2027-01-08 12:00:00', ['unit' => 1])->assertStatus(400);
        $this->order($this->line($room, '2027-01-06', '2027-01-08'))->assertOk();
        $this->check($room, '2027-01-07 14:00:00', '2027-01-09 12:00:00')->assertStatus(400);
        $this->check($room, '2027-01-08 14:00:00', '2027-01-09 12:00:00')->assertOk(); // the checkout day
        $this->check($room, '2027-01-01 14:00:00', '2027-01-03 12:00:00')->assertStatus(422);

        $this->createBusiness('hotel', 'second');
        $this->check($room, '2027-01-20 14:00:00', '2027-01-21 12:00:00')->assertNotFound();
    }

    public function test_a_service_is_limited_only_with_both_a_limit_and_a_duration(): void
    {
        foreach ([[], ['max_bookings' => 1], ['duration' => 60], ['max_bookings' => 0, 'duration' => 60]] as $itemable) {
            $service = $this->service(5, $itemable);
            foreach ([1, 2, 3] as $ignored) {
                $this->assertSame(200, $this->checkService($service, '10:00'));
                $this->orderService($service, '10:00')->assertOk();
            }
            $this->order(['item_id' => $service->id, 'price_id' => $service->prices[0]->id, 'count' => 2])->assertOk();
        }
    }

    public function test_a_limited_service_is_refused_when_its_places_are_taken(): void
    {
        $service = $this->service(5, ['max_bookings' => 2, 'duration' => 60]);
        $id = $this->orderService($service, '10:00')->assertOk()->json('id');
        // 10:00 in Kuwait for an hour, whatever end the app sends
        $this->assertSame(['2027-01-06 07:00:00', '2027-01-06 08:00:00'],
            array_values(Reservation::where('order_id', $id)->sole()->only(['from', 'to'])));
        $this->orderService($service, '10:30')->assertOk();

        foreach (['10:00', '10:45', '09:45'] as $full) {
            $this->assertSame(400, $this->checkService($service, $full));
            $this->orderService($service, $full)->assertStatus(400);
        }
        foreach (['09:30', '11:00'] as $free) {
            $this->assertSame(200, $this->checkService($service, $free));
            $this->orderService($service, $free)->assertOk();
        }
        $this->assertSame(4, Reservation::count());
        $this->assertSame(4, Order::count());
    }

    public function test_bookings_that_do_not_overlap_each_other_use_one_place(): void
    {
        $service = $this->service(5, ['max_bookings' => 2, 'duration' => 60]);
        foreach (['09:30', '10:30', '10:00'] as $from) // the last one overlaps both, but never more than one at once
            $this->orderService($service, $from)->assertOk();
        $this->orderService($service, '10:15')->assertStatus(400);
    }

    public function test_a_limited_service_needs_a_time_and_one_booking_per_line(): void
    {
        $service = $this->service(5, ['max_bookings' => 2, 'duration' => 60]);
        $this->order(['item_id' => $service->id, 'price_id' => $service->prices[0]->id])->assertStatus(422);
        $this->orderService($service, '10:00', ['count' => 2])->assertStatus(422);
        $line = ['item_id' => $service->id, 'price_id' => $service->prices[0]->id,
            'reservation' => ['from' => '2027-01-06 10:00:00', 'to' => '2027-01-06 11:00:00']];
        $this->order($line, $line, $line)->assertStatus(400);
        $this->assertSame([0, 0], [Order::count(), Reservation::count()]);
        $this->order($line, $line)->assertOk();
    }

    public function test_staff_changes_respect_the_service_limit(): void
    {
        $service = $this->service(5, ['max_bookings' => 1, 'duration' => 60]);
        $booking = fn($from) => Reservation::where('order_id', $this->orderService($service, $from)->assertOk()->json('id'))->sole();
        [$first, $second] = [$booking('10:00'), $booking('12:00')];
        $move = fn($reservation, $from) => $this->postJson($this->staffUrl($reservation),
            ['from' => "2027-01-06 $from:00", 'to' => '2027-01-06 23:00:00']);
        $move($second, '10:30')->assertStatus(400);
        $move($second, '12:30')->assertOk();
        $this->assertSame('2027-01-06 10:30:00', $second->fresh()->to);

        // a canceled booking frees its place, and needs a free one to be restored
        $this->postJson($this->staffUrl($first), ['status' => 'canceled'])->assertOk();
        $third = $booking('10:00');
        $this->postJson($this->staffUrl($first), ['status' => 'pending'])->assertStatus(400);

        // a booking that has its place keeps it when the service changes
        app(ItemRepository::class)->updateModel($service->id, ['itemable' => ['duration' => 600]]);
        $this->assertSame([1, 600], array_values($service->fresh()->itemable->only(['max_bookings', 'duration'])));
        $this->postJson($this->staffUrl($third), ['status' => 'completed'])->assertOk();
    }

    private function mealOrder(): Invoice
    {
        $meal = $this->item([], [['price' => 3]], null);
        $meal->locales()->create(['name' => 'Club Sandwich', 'locale' => 'en']);
        $orderId = $this->order(['item_id' => $meal->id, 'price_id' => $meal->prices[0]->id, 'count' => 2])
            ->assertOk()->assertJson(['total_price' => 6, 'refund_amount' => 0])->json('id');
        return Invoice::where('order_id', $orderId)->sole();
    }

    public function test_room_service_and_meals_can_be_ordered_together(): void
    {
        Event::fake([NewOrder::class]);
        $orderId = $this->mixedOrder()->assertOk()->assertJson(['total_price' => 191, 'refund_amount' => 20])->json('id');

        [$room, $cleaning] = Reservation::where('order_id', $orderId)->orderBy('id')->get()->all();
        $this->assertSame([HotelRoom::class, HotelService::class],
            [$room->reservable->itemable_type, $cleaning->reservable->itemable_type]);
        $this->assertSame([$room->id], Invoice::where('order_id', $orderId)->pluck('reservation_id')->unique()->all());
        // staff are told about the meals, the reservation alert only covers the room
        Event::assertDispatched(NewOrder::class);
    }

    public function test_only_reservations_do_not_send_the_new_order_alert(): void
    {
        Event::fake([NewOrder::class]);
        $this->order($this->line($this->item(), '2027-01-06', '2027-01-09'))->assertOk();
        Event::assertNotDispatched(NewOrder::class);
    }

    public function test_paying_completes_every_reservation_of_the_order(): void
    {
        // online payments mark the order paid
        $order = Order::find($this->mixedOrder()->json('id'));
        $order->update(['paid' => true]);
        $this->assertSame(['completed', 'completed'], Reservation::where('order_id', $order->id)->pluck('status')->all());

        // staff mark the invoice paid
        $order = Order::find($this->mixedOrder()->json('id'));
        $credit = $order->invoices()->where('type', 'credit')->sole();
        app(InvoiceRepository::class)->update($credit->id, ['status' => 'paid']);
        $this->assertSame(['completed', 'completed'], Reservation::where('order_id', $order->id)->pluck('status')->all());
    }

    public function test_order_without_reservation_can_be_paid_online(): void
    {
        $this->assertTrue(app(PaymentController::class)->paymentAvailableInvoice($this->mealOrder()->reference_id));
    }

    public function test_order_without_reservation_can_be_marked_paid(): void
    {
        $this->assertSame('paid', app(InvoiceRepository::class)->update($this->mealOrder()->id, ['status' => 'paid'])->status);
    }

    public function test_order_without_reservation_has_an_invoice_page(): void
    {
        $invoice = $this->mealOrder();
        $this->get("/invoices/$invoice->reference_id")->assertOk()
            ->assertSee('Club Sandwich')->assertSee($invoice->reference_id)->assertSee('Guest');
        $this->get("/invoices/$invoice->reference_id?lang=ar")->assertOk();
    }

    public function test_reservation_invoice_page_still_works(): void
    {
        $order = Order::find($this->order($this->line($this->item(), '2027-01-06', '2027-01-09'))->json('id'));
        $this->get('/invoices/' . $order->invoices[0]->reference_id)->assertOk()->assertSee('160')
            ->assertSee('Booking from')->assertDontSee('invoices.');
    }

    public function test_other_items_and_chalets_keep_their_pricing(): void
    {
        $product = $this->item(['amount' => 5], [['price' => 3]], null);
        $this->order(['item_id' => $product->id, 'price_id' => $product->prices[0]->id, 'count' => 2])
            ->assertOk()->assertJson(['total_price' => 6]);

        $this->createBusiness('chalet');
        $chalet = $this->item(['units' => 1, 'insurance' => 10], [['price' => 200]], null);
        $line = $this->line($chalet, '2027-01-06', '2027-01-09', [], ['price_id' => $chalet->prices[0]->id]);
        $this->order($line)->assertOk()->assertJson(['total_price' => 210, 'refund_amount' => 10]);
        $this->order($line)->assertStatus(400);
    }
}
