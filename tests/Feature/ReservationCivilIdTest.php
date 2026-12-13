<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReservationCivilIdTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Branch $branch;
    private Item $item;
    private User $owner;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        // Only the app's broadcast events: a plain Event::fake() would also silence model events
        Event::fake([\App\Events\NewReservation::class, \App\Events\UpdateReservation::class,
            \App\Events\NewOrder::class, \App\Events\UpdateOrder::class]);
        Queue::fake();
        Notification::fake();
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->owner->assignRole(Role::findOrCreate(RolesConstants::BUSINESS_OWNER, 'web'));
        $this->business = Business::create(['name' => 'Biz', 'user_id' => $this->owner->id, 'slug' => 'biz', 'type' => 'restaurant']);
        $this->owner->forceFill(['business_id' => $this->business->id])->save();
        $menu = Menu::create(['slug' => 'menu', 'business_id' => $this->business->id, 'user_id' => $this->owner->id]);
        $this->branch = Branch::create(['business_id' => $this->business->id, 'menu_id' => $menu->id, 'slug' => 'branch']);
        $category = Category::create(['user_id' => $this->owner->id, 'menu_id' => $menu->id, 'business_id' => $this->business->id, 'type' => 'product']);
        $this->item = Item::create(['category_id' => $category->id, 'user_id' => $this->owner->id, 'business_id' => $this->business->id]);
        $this->customer = User::create(['name' => 'Cust', 'email' => 'cust@test.dev', 'password' => bcrypt('secret-123')]);
        foreach (['reservations.create', 'reservations.update', 'invoices.create'] as $p) {
            $name = "branch.{$this->branch->id}.$p";
            $this->owner->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
    }

    private function staffReservation(array $extra)
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        return $this->postJson("/api/business/{$this->business->id}/branches/{$this->branch->id}/reservations", $extra + [
            'from' => '2027-01-10 14:00:00', 'to' => '2027-01-11 12:00:00',
            'reservable_type' => Item::class, 'reservable_id' => $this->item->id,
            'reserved_for_id' => $this->customer->id, 'status' => 'pending',
        ]);
    }

    public function test_staff_reservation_saves_the_customers_civil_id(): void
    {
        $r = $this->staffReservation(['civil_id' => '/storage/civil/abc.jpg']);
        $this->assertSame(200, $r->status(), $r->getContent());
        $this->assertSame('/storage/civil/abc.jpg', $this->customer->fresh()->civil_id);
        $this->assertNull($this->owner->fresh()->civil_id);
    }

    public function test_existing_civil_id_is_not_overwritten(): void
    {
        $this->customer->forceFill(['civil_id' => 'old'])->save();
        $this->staffReservation(['civil_id' => 'new'])->assertOk();
        $this->assertSame('old', $this->customer->fresh()->civil_id);
    }

    public function test_staff_update_saves_the_civil_id(): void
    {
        $id = $this->staffReservation([])->assertOk()->json('id');
        $this->assertNull($this->customer->fresh()->civil_id);
        $r = $this->postJson("/api/business/{$this->business->id}/branches/{$this->branch->id}/reservations/$id",
            ['civil_id' => 'upd.jpg']);
        $this->assertSame(200, $r->status(), $r->getContent());
        $this->assertSame('upd.jpg', $this->customer->fresh()->civil_id);
    }

    public function test_customer_order_with_reservation_saves_civil_id(): void
    {
        $price = \App\Models\Price::create(['price' => 10, 'priceable_type' => Item::class, 'priceable_id' => $this->item->id,
            'user_id' => $this->owner->id]);
        Sanctum::actingAs($this->customer, [], 'sanctum');
        $r = $this->postJson("/api/webapp/business/{$this->business->id}/branches/{$this->branch->id}/orders", [
            'order_lines' => [['item_id' => $this->item->id, 'count' => 1, 'price_id' => $price->id,
                'reservation' => ['from' => '2027-02-10 14:00:00', 'to' => '2027-02-11 12:00:00', 'civil_id' => 'order.jpg']]],
        ]);
        $this->assertSame(200, $r->status(), substr($r->getContent(), 0, 800));
        $this->assertSame(1, Reservation::count());
        $this->assertSame('order.jpg', $this->customer->fresh()->civil_id);
    }

    public function test_order_updating_an_existing_reservation_saves_civil_id(): void
    {
        $price = \App\Models\Price::create(['price' => 10, 'priceable_type' => Item::class, 'priceable_id' => $this->item->id,
            'user_id' => $this->owner->id]);
        Sanctum::actingAs($this->customer, [], 'sanctum');
        $url = "/api/webapp/business/{$this->business->id}/branches/{$this->branch->id}/orders";
        $line = ['item_id' => $this->item->id, 'count' => 1, 'price_id' => $price->id,
            'reservation' => ['from' => '2027-03-10 14:00:00', 'to' => '2027-03-11 12:00:00']];
        $this->postJson($url, ['order_lines' => [$line]])->assertOk();
        $reservation = Reservation::firstOrFail();
        $this->assertNull($this->customer->fresh()->civil_id);

        $line['reservation'] += ['id' => $reservation->id, 'civil_id' => 'later.jpg'];
        $r = $this->postJson($url, ["order_lines" => [$line]]);
        $this->assertSame(200, $r->status(), substr($r->getContent(), 0, 600));
        $this->assertSame('later.jpg', $this->customer->fresh()->civil_id);
    }
}
