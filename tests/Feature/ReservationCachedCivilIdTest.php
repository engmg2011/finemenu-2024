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
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The cached reservation data (data.reserved_for.civil_id) carries the civil id, on every path. */
class ReservationCachedCivilIdTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Branch $branch;
    private Item $item;
    private Item $otherItem;
    private Price $price;
    private User $customer;
    private User $victim;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        // Only the app's broadcast events: a plain Event::fake() would also silence model events
        Event::fake([\App\Events\NewReservation::class, \App\Events\UpdateReservation::class,
            \App\Events\NewOrder::class, \App\Events\UpdateOrder::class]);
        Queue::fake();
        Notification::fake();
        $this->owner = $owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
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
        foreach (['reservations.create', 'reservations.update'] as $p) {
            $owner->givePermissionTo(Permission::findOrCreate("branch.{$this->branch->id}.$p", 'web'));
        }
        $this->victim = User::create(['name' => 'Victim', 'email' => 'victim@test.dev', 'password' => bcrypt('secret-123')]);
    }

    private function order(array $reservation): Reservation
    {
        Sanctum::actingAs($this->customer, [], 'sanctum');
        $r = $this->postJson("/api/webapp/business/{$this->business->id}/branches/{$this->branch->id}/orders", [
            'order_lines' => [['item_id' => $this->item->id, 'count' => 1, 'price_id' => $this->price->id,
                'reservation' => $reservation + ['from' => '2027-02-10 14:00:00', 'to' => '2027-02-11 12:00:00']]],
        ]);
        $this->assertSame(200, $r->status(), substr($r->getContent(), 0, 500));
        return Reservation::latest('id')->firstOrFail();
    }

    private function staff(string $path, array $body): Reservation
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $r = $this->postJson("/api/business/{$this->business->id}/branches/{$this->branch->id}/reservations$path", $body);
        $this->assertSame(200, $r->status(), substr($r->getContent(), 0, 500));
        return Reservation::findOrFail($r->json('id'));
    }

    private function staffCreate(array $extra = []): Reservation
    {
        return $this->staff('', $extra + ['from' => '2027-01-10 14:00:00', 'to' => '2027-01-11 12:00:00',
            'reservable_type' => Item::class, 'reservable_id' => $this->item->id,
            'reserved_for_id' => $this->customer->id, 'status' => 'pending']);
    }

    private function cached(Reservation $r): ?string
    {
        return $r->fresh()->data['reserved_for']['civil_id'] ?? null;
    }

    public function test_staff_create_with_civil_id(): void
    {
        $this->assertSame('staff.jpg', $this->cached($this->staffCreate(['civil_id' => 'staff.jpg'])));
    }

    public function test_staff_create_falls_back_to_the_profile(): void
    {
        $this->customer->forceFill(['civil_id' => 'profile.jpg'])->save();
        $this->assertSame('profile.jpg', $this->cached($this->staffCreate()));
    }

    public function test_staff_update_with_a_new_civil_id(): void
    {
        $res = $this->staffCreate();
        $this->staff("/{$res->id}", ['civil_id' => 'updated.jpg']);
        $this->assertSame('updated.jpg', $this->cached($res));
    }

    public function test_staff_update_without_civil_id_keeps_it(): void
    {
        $res = $this->staffCreate(['civil_id' => 'kept.jpg']);
        $this->staff("/{$res->id}", ['notes' => ['text' => 'x']]);
        $this->assertSame('kept.jpg', $this->cached($res));
    }

    public function test_customer_order_with_civil_id(): void
    {
        $this->assertSame('order.jpg', $this->cached($this->order(['civil_id' => 'order.jpg'])));
    }

    public function test_customer_order_falls_back_to_the_profile(): void
    {
        $this->customer->forceFill(['civil_id' => 'profile.jpg'])->save();
        $this->assertSame('profile.jpg', $this->cached($this->order([])));
    }

    public function test_order_then_staff_update_keeps_it(): void
    {
        $res = $this->order(['civil_id' => 'order.jpg']);
        $this->staff("/{$res->id}", ['notes' => ['text' => 'x']]);
        $this->assertSame('order.jpg', $this->cached($res));
    }
}
