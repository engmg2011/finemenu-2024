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
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** One order, booking or invoice is the one in the URL, only for its customer or for staff of its branch. */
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
                'order_id' => $order->id, 'status' => 'pending', 'data' => []]);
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

    /** A booking with its invoice, and invoices staff of the branch must not reach. */
    private function ownAndForeign(): array
    {
        $guest = $this->user('guest');
        Sanctum::actingAs($this->staff);
        return [$this->records($guest, $this->branch), [$this->records($guest, $this->otherBranch)['invoices'],
            $this->records($guest, $this->otherBusinessBranch)['invoices']]];
    }

    public function test_staff_change_and_delete_only_invoices_of_the_branch(): void
    {
        [$own, $foreign] = $this->ownAndForeign();
        foreach ($foreign as $id) {
            $this->postJson($this->url("invoices/$id", ''), ['status' => 'paid', 'amount' => 0])->assertNotFound();
            $this->postJson($this->url("invoices/$id/delete", ''))->assertNotFound();
            $this->assertEquals(['pending', 1], [Invoice::find($id)->status, Invoice::find($id)->amount]);
        }

        $reference = Invoice::find($own['invoices'])->reference_id;
        $this->postJson($this->url("invoices/$own[invoices]", ''), ['status' => 'paid', 'amount' => 5, 'payment_type' => 'online',
            'reference_id' => 'X', 'business_id' => $this->otherBusinessBranch->business_id, 'branch_id' => $this->otherBusinessBranch->id])
            ->assertOk()->assertJson(['status' => 'paid', 'amount' => 5, 'reference_id' => $reference,
                'business_id' => $this->branch->business_id, 'branch_id' => $this->branch->id]);
        $this->postJson($this->url("invoices/$own[invoices]/delete", ''))->assertOk();
        $this->assertNull(Invoice::find($own['invoices']));
    }

    public function test_a_booking_changes_only_its_own_invoices(): void
    {
        [$own, $foreign] = $this->ownAndForeign();
        $branch = "branch.{$this->branch->id}";
        foreach ([$branch, "$branch.reservations.create", "$branch.reservations.update", "$branch.invoices.create"] as $permission) {
            Permission::findOrCreate($permission, 'web');
            $this->staff->givePermissionTo($permission);
        }
        $sameBranch = $this->records($this->user('other'), $this->branch)['invoices'];
        $url = $this->url("reservations/$own[reservations]", '');
        foreach ([...$foreign, $sameBranch] as $id) {
            $this->postJson($url, ['invoices' => [['id' => $id, 'status' => 'paid', 'amount' => 0]]])->assertNotFound();
            $this->assertEquals(['pending', 1], [Invoice::find($id)->status, Invoice::find($id)->amount]);
        }
        $this->postJson($url, ['invoices' => [['id' => $own['invoices'], 'amount' => 7], ['amount' => 2, 'type' => 'credit',
            'status' => 'pending', 'payment_type' => 'cash']]])->assertOk();
        $this->assertEquals([7, 2], Invoice::where('reservation_id', $own['reservations'])->orderBy('id')->pluck('amount')->all());
    }
}
