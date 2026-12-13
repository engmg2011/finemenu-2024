<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Price;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A customer's order creates its reservation; the request can't set what the server decides. */
class ReservationOrderFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Branch $branch;
    private Item $item;
    private Item $otherItem;
    private Price $price;
    private User $customer;
    private User $victim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        // Only the app's broadcast events: a plain Event::fake() would also silence model events
        Event::fake([\App\Events\NewReservation::class, \App\Events\UpdateReservation::class,
            \App\Events\NewOrder::class, \App\Events\UpdateOrder::class]);
        Queue::fake();
        Notification::fake();
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $owner->assignRole(Role::findOrCreate(RolesConstants::BUSINESS_OWNER, 'web'));
        $this->business = Business::create(['name' => 'Biz', 'user_id' => $owner->id, 'slug' => 'biz', 'type' => 'restaurant']);
        $owner->forceFill(['business_id' => $this->business->id])->save();
        $menu = Menu::create(['slug' => 'menu', 'business_id' => $this->business->id, 'user_id' => $owner->id]);
        $this->branch = Branch::create(['business_id' => $this->business->id, 'menu_id' => $menu->id, 'slug' => 'branch']);
        $category = Category::create(['user_id' => $owner->id, 'menu_id' => $menu->id, 'business_id' => $this->business->id, 'type' => 'product']);
        $this->item = Item::create(['category_id' => $category->id, 'user_id' => $owner->id, 'business_id' => $this->business->id]);
        $this->otherItem = Item::create(['category_id' => $category->id, 'user_id' => $owner->id, 'business_id' => $this->business->id]);
        $this->price = Price::create(['price' => 10, 'priceable_type' => Item::class, 'priceable_id' => $this->item->id, 'user_id' => $owner->id]);
        $this->customer = User::create(['name' => 'Cust', 'email' => 'cust@test.dev', 'password' => bcrypt('secret-123')]);
        $this->victim = User::create(['name' => 'Victim', 'email' => 'victim@test.dev', 'password' => bcrypt('secret-123')]);
    }

    private function order(array $reservation, array $extra = [])
    {
        Sanctum::actingAs($this->customer, [], 'sanctum');
        return $this->postJson("/api/webapp/business/{$this->business->id}/branches/{$this->branch->id}/orders", $extra + [
            'order_lines' => [['item_id' => $this->item->id, 'count' => 1, 'price_id' => $this->price->id,
                'reservation' => $reservation + ['from' => '2027-02-10 14:00:00', 'to' => '2027-02-11 12:00:00']]],
        ]);
    }

    public function test_a_normal_booking_still_works(): void
    {
        $r = $this->order(['notes' => ['text' => 'late arrival'], 'civil_id' => 'cid.jpg', 'unit' => 2]);
        $this->assertSame(200, $r->status(), substr($r->getContent(), 0, 600));
        $reservation = Reservation::firstOrFail();
        $order = Order::firstOrFail();
        $this->assertSame([$this->item->id, $order->id, $this->customer->id, $this->customer->id, 'pending', 2],
            [(int) $reservation->reservable_id, (int) $reservation->order_id, (int) $reservation->reserved_for_id,
                (int) $reservation->reserved_by_id, $reservation->status, (int) $reservation->unit]);
        $this->assertSame('cid.jpg', $this->customer->fresh()->civil_id);
    }

    public function test_server_decided_fields_can_not_be_forged(): void
    {
        $other = Order::create(['user_id' => $this->victim->id, 'orderable_type' => Branch::class, 'orderable_id' => $this->branch->id]);
        $r = $this->order([
            'status' => 'completed', 'reserved_for_id' => $this->victim->id, 'reserved_by_id' => $this->victim->id,
            'order_id' => $other->id, 'order_line_id' => 999, 'reservable_id' => $this->otherItem->id,
            'business_id' => 999, 'branch_id' => 999, 'created_at' => '2020-01-01 00:00:00', 'civil_id' => 'forged.jpg',
        ], ['reserved_for_id' => $this->victim->id]);
        $this->assertSame(200, $r->status(), substr($r->getContent(), 0, 600));
        $reservation = Reservation::firstOrFail();
        $this->assertSame('pending', $reservation->status);
        $this->assertSame($this->customer->id, (int) $reservation->reserved_for_id);
        $this->assertSame($this->customer->id, (int) $reservation->reserved_by_id);
        $this->assertNotSame($other->id, (int) $reservation->order_id);
        $this->assertSame($this->item->id, (int) $reservation->reservable_id);
        $this->assertSame([$this->business->id, $this->branch->id], [(int) $reservation->business_id, (int) $reservation->branch_id]);
        $this->assertNotSame('2020', $reservation->created_at->format('Y'));
        $this->assertNull($this->victim->fresh()->civil_id, 'the civil id went to the customer, not the victim');
        $this->assertSame('forged.jpg', $this->customer->fresh()->civil_id);
    }

    public function test_an_order_can_not_change_an_existing_reservation(): void
    {
        $theirs = Reservation::create(['from' => '2027-05-01 14:00:00', 'to' => '2027-05-02 12:00:00',
            'reservable_type' => Item::class, 'reservable_id' => $this->item->id, 'reserved_for_id' => $this->victim->id,
            'reserved_by_id' => $this->victim->id, 'business_id' => $this->business->id, 'branch_id' => $this->branch->id,
            'status' => 'completed']);
        $this->order(['id' => $theirs->id, 'from' => '2027-06-01 14:00:00', 'to' => '2027-06-02 12:00:00'])->assertStatus(422);
        $fresh = $theirs->fresh();
        $this->assertSame(['completed', $this->victim->id, '2027-05-01'],
            [$fresh->status, (int) $fresh->reserved_for_id, \Illuminate\Support\Carbon::parse($fresh->from)->format('Y-m-d')]);
        $this->assertSame(0, Order::count(), 'the whole order is rolled back');
    }
}
