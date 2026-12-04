<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/**
 * Reading orders, invoices and reservations: only those of the URL branch, with the
 * branch read permission; customer "my ..." routes 404 instead of crashing on unknown ids.
 */
class ReadScopeTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private Business $bizA;
    private Branch $branchA;
    private Branch $branchA2;
    private Branch $branchB;
    private User $ownerA;
    private User $driverA;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema([RolesConstants::BUSINESS_OWNER, RolesConstants::DRIVER]);
        $this->ownerA = $this->makeUser('owner-a@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $ownerB = $this->makeUser('owner-b@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $this->bizA = Business::create(['name' => 'A', 'user_id' => $this->ownerA->id]);
        $bizB = Business::create(['name' => 'B', 'user_id' => $ownerB->id]);
        $this->ownerA->update(['business_id' => $this->bizA->id]);
        $this->branchA = Branch::create(['business_id' => $this->bizA->id, 'slug' => 'a1']);
        $this->branchA2 = Branch::create(['business_id' => $this->bizA->id, 'slug' => 'a2']);
        $this->branchB = Branch::create(['business_id' => $bizB->id, 'slug' => 'b1']);
        $this->driverA = $this->makeUser('driver-a@test.dev', $this->bizA->id, RolesConstants::DRIVER);
        $this->customer = $this->makeUser('customer@test.dev', null);
    }

    private function url(Branch $branch, string $path): string
    {
        return "/api/business/{$this->bizA->id}/branches/{$branch->id}/$path";
    }

    private function order(Branch $branch, ?User $by = null): Order
    {
        $id = DB::table('orders')->insertGetId(['orderable_type' => Branch::class, 'orderable_id' => $branch->id,
            'business_id' => $branch->business_id, 'user_id' => $by?->id, 'created_at' => now(), 'updated_at' => now()]);
        return Order::find($id);
    }

    private function invoice(Branch $branch, ?User $for = null): Invoice
    {
        return Invoice::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id,
            'amount' => 5, 'reference_id' => uniqid(), 'invoice_for_id' => $for?->id]);
    }

    private function reservation(Branch $branch, ?User $for = null): Reservation
    {
        $id = DB::table('reservations')->insertGetId(['business_id' => $branch->business_id,
            'branch_id' => $branch->id, 'reserved_for_id' => $for?->id, 'created_at' => now(), 'updated_at' => now()]);
        return Reservation::find($id);
    }

    // ---- business side ---------------------------------------------------------

    public function test_order_of_other_branch_or_business_is_404(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $orderB = $this->order($this->branchB);
        $orderA2 = $this->order($this->branchA2);
        $this->getJson($this->url($this->branchA, "orders/{$orderB->id}"))->assertNotFound();
        $this->getJson($this->url($this->branchA, "orders/{$orderA2->id}"))->assertNotFound();
        $this->getJson($this->url($this->branchA2, "orders/{$orderA2->id}"))->assertOk();
    }

    public function test_orders_need_read_permission(): void
    {
        Sanctum::actingAs($this->driverA, [], 'sanctum');
        $orderA = $this->order($this->branchA);
        $this->getJson($this->url($this->branchA, 'orders'))->assertForbidden();
        $this->getJson($this->url($this->branchA, "orders/{$orderA->id}"))->assertForbidden();
    }

    public function test_invoice_of_other_branch_is_404_and_own_is_readable(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $invB = $this->invoice($this->branchB);
        $invA = $this->invoice($this->branchA);
        $this->getJson($this->url($this->branchA, "invoices/{$invB->id}"))->assertNotFound();
        $this->getJson($this->url($this->branchA, "invoices/{$invA->id}"))->assertOk()
            ->assertJsonPath('id', $invA->id);
    }

    public function test_invoice_list_returns_this_branch_invoices(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $invA = $this->invoice($this->branchA);
        $this->invoice($this->branchA2);
        $this->invoice($this->branchB);
        $ids = collect($this->getJson($this->url($this->branchA, 'invoices'))->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$invA->id], $ids->all());
    }

    public function test_invoices_need_read_permission(): void
    {
        Sanctum::actingAs($this->driverA, [], 'sanctum');
        $invA = $this->invoice($this->branchA);
        $this->getJson($this->url($this->branchA, 'invoices'))->assertForbidden();
        $this->getJson($this->url($this->branchA, "invoices/{$invA->id}"))->assertForbidden();
    }

    public function test_reservation_of_other_branch_is_404_and_needs_permission(): void
    {
        $resB = $this->reservation($this->branchB);
        $resA2 = $this->reservation($this->branchA2);
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson($this->url($this->branchA, "reservations/{$resB->id}"))->assertNotFound();
        $this->getJson($this->url($this->branchA, "reservations/{$resA2->id}"))->assertNotFound();

        Sanctum::actingAs($this->driverA, [], 'sanctum');
        $this->getJson($this->url($this->branchA2, "reservations/{$resA2->id}"))->assertForbidden();
    }

    public function test_kitchen_routes_are_gone(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson("/api/business/{$this->bizA->id}/branches/kitchen/business/{$this->branchB->business_id}")
            ->assertNotFound();
    }

    // ---- customer side -----------------------------------------------------------

    private function webapp(string $path): string
    {
        return "/api/webapp/business/{$this->bizA->id}/branches/{$this->branchA->id}/$path";
    }

    public function test_customer_routes_404_for_unknown_or_foreign_records(): void
    {
        Sanctum::actingAs($this->customer, [], 'sanctum');
        $other = $this->makeUser('other@test.dev', null);
        foreach (['orders', 'invoices', 'reservations'] as $type) {
            $this->getJson($this->webapp("$type/999999"))->assertNotFound();
        }
        $this->getJson($this->webapp('orders/' . $this->order($this->branchA, $other)->id))->assertNotFound();
        $this->getJson($this->webapp('invoices/' . $this->invoice($this->branchA, $other)->id))->assertNotFound();
        $this->getJson($this->webapp('reservations/' . $this->reservation($this->branchA, $other)->id))->assertNotFound();
    }

    public function test_customer_reads_own_invoice(): void
    {
        Sanctum::actingAs($this->customer, [], 'sanctum');
        $inv = $this->invoice($this->branchA, $this->customer);
        $this->getJson($this->webapp("invoices/{$inv->id}"))->assertOk()->assertJsonPath('id', $inv->id);
    }
}
