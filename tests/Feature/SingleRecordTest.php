<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Middleware\RoleMiddleware;
use Tests\TestCase;

/** Opening one order, booking or invoice returns the one in the URL, only to its customer or to staff of its branch. */
class SingleRecordTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private Branch $otherBranch;
    private Branch $otherBusinessBranch;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RoleMiddleware::class);
        [$this->staff, $this->branch, $this->otherBranch] = $this->makeBusiness('a');
        [, $this->otherBusinessBranch] = $this->makeBusiness('b');
    }

    private function user(string $name): User
    {
        return User::create(['name' => $name, 'email' => "$name@example.com", 'password' => 'x']);
    }

    /** The owner and two branches of a new business. */
    private function makeBusiness(string $tag): array
    {
        $owner = $this->user("owner-$tag");
        $business = Business::create(['name' => $tag, 'slug' => $tag, 'type' => 'hotel', 'user_id' => $owner->id]);
        $owner->update(['business_id' => $business->id]);
        $menu = Menu::create(['slug' => $tag, 'business_id' => $business->id, 'user_id' => $owner->id]);
        $branch = fn($n) => Branch::create(['slug' => "$tag-$n", 'business_id' => $business->id, 'menu_id' => $menu->id]);
        return [$owner, $branch(1), $branch(2)];
    }

    /** @return array{orders: int, reservations: int, invoices: int} ids by the name used in the URL */
    private function records(User $customer, Branch $branch): array
    {
        $owned = ['business_id' => $branch->business_id, 'branch_id' => $branch->id];
        $category = Category::create(['user_id' => $customer->id, 'menu_id' => $branch->menu_id, 'business_id' => $branch->business_id]);
        $item = Item::create(['category_id' => $category->id, 'user_id' => $customer->id]);
        $order = Order::create(['user_id' => $customer->id, 'orderable_type' => Branch::class, 'orderable_id' => $branch->id]);
        $reservation = Reservation::create($owned + ['from' => now(), 'to' => now()->addDay(), 'reservable_type' => Item::class,
                'reservable_id' => $item->id, 'reserved_for_id' => $customer->id, 'reserved_by_id' => $customer->id,
                'order_id' => $order->id, 'status' => 'pending']);
        $invoice = Invoice::create($owned + ['amount' => 1, 'reference_id' => "R$order->id", 'type' => 'credit', 'status' => 'pending',
                'invoice_for_id' => $customer->id, 'reservation_id' => $reservation->id]);
        return ['orders' => $order->id, 'reservations' => $reservation->id, 'invoices' => $invoice->id];
    }

    private function url(string $path, string $prefix = 'webapp/'): string
    {
        return "/api/{$prefix}business/{$this->branch->business_id}/branches/{$this->branch->id}/$path";
    }

    public function test_customer_opens_only_their_own_records(): void
    {
        [$guest, $other] = [$this->user('guest'), $this->user('other')];
        $first = $this->records($guest, $this->branch);
        $foreign = $this->records($other, $this->branch);
        $last = $this->records($guest, $this->branch);

        Sanctum::actingAs($guest);
        foreach (['orders', 'reservations', 'invoices'] as $type) {
            foreach ([$first, $last] as $own)
                $this->getJson($this->url("$type/$own[$type]"))->assertOk()->assertJsonPath('id', $own[$type]);
            $this->getJson($this->url("$type/$foreign[$type]"))->assertNotFound();
            $this->getJson($this->url("$type/999999"))->assertNotFound();
        }
    }

    public function test_staff_open_only_the_records_of_the_branch(): void
    {
        $guest = $this->user('guest');
        $this->records($guest, $this->branch);
        $last = $this->records($guest, $this->branch);
        $foreign = [$this->records($guest, $this->otherBranch), $this->records($guest, $this->otherBusinessBranch)];

        Sanctum::actingAs($this->staff);
        foreach (['orders', 'reservations', 'invoices'] as $type) {
            $this->getJson($this->url("$type/$last[$type]", ''))->assertOk()->assertJsonPath('id', $last[$type]);
            foreach ($foreign as $record)
                $this->getJson($this->url("$type/$record[$type]", ''))->assertNotFound();
        }
        // another business's branch under the staff's own business
        $url = "/api/business/{$this->branch->business_id}/branches/{$this->otherBusinessBranch->id}/orders/{$foreign[1]['orders']}";
        $this->getJson($url)->assertNotFound();
    }
}
