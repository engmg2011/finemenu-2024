<?php

namespace Tests\Feature;

use App\Http\Middleware\SetTenantFromRoute;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Order;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/**
 * Public / customer routes take the tenant from the URL (SetTenantFromRoute).
 */
class WebappTenantTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private Business $bizA;
    private Business $bizB;
    private Branch $branchA;
    private Branch $branchB;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema();
        $owner = $this->makeUser('owner@test.dev', null);
        $this->bizA = Business::create(['name' => 'A', 'user_id' => $owner->id]);
        $this->bizB = Business::create(['name' => 'B', 'user_id' => $owner->id]);
        $this->branchA = Branch::create(['business_id' => $this->bizA->id, 'slug' => 'branch-a']);
        Branch::create(['business_id' => $this->bizA->id, 'slug' => 'branch-a2']);
        $this->branchB = Branch::create(['business_id' => $this->bizB->id, 'slug' => 'branch-b']);
        $this->customer = $this->makeUser('customer@test.dev', null);

        // Probe routes report the tenant seen inside the request
        Route::middleware(SetTenantFromRoute::class)->group(function () {
            Route::get('api/probe/business/{businessId}/branches/{branchId}', fn() => ['tenant' => TenantContext::id()]);
            Route::get('api/probe/branches/{slug}', fn() => ['tenant' => TenantContext::id()]);
        });
    }

    public function test_tenant_comes_from_business_in_url(): void
    {
        $this->getJson("/api/probe/business/{$this->bizA->id}/branches/{$this->branchA->id}")
            ->assertOk()->assertJsonPath('tenant', $this->bizA->id);
        $this->assertNull(TenantContext::id(), 'cleared after the request');
    }

    public function test_tenant_comes_from_branch_slug(): void
    {
        $this->getJson('/api/probe/branches/branch-b')->assertOk()->assertJsonPath('tenant', $this->bizB->id);
        $this->getJson('/api/probe/branches/no-such-branch')->assertOk()->assertJsonPath('tenant', null);
    }

    public function test_unknown_business_or_foreign_branch_is_404(): void
    {
        $this->getJson("/api/probe/business/999999/branches/{$this->branchA->id}")->assertNotFound();
        $this->getJson("/api/probe/business/{$this->bizA->id}/branches/{$this->branchB->id}")->assertNotFound();
        $this->getJson("/api/webapp/business/{$this->bizA->id}/branches/{$this->branchB->id}/reservations/filter?"
            . http_build_query(['from' => '2026-01-01 00:00:00', 'to' => '2026-01-02 00:00:00']))->assertNotFound();
        $this->getJson('/api/webapp/business/999999/branches')->assertNotFound();
    }

    public function test_public_branch_list_is_the_url_business(): void
    {
        $slugs = collect($this->getJson("/api/webapp/business/{$this->bizA->id}/branches")->assertOk()->json('data'))
            ->pluck('slug')->sort()->values()->all();
        $this->assertSame(['branch-a', 'branch-a2'], $slugs);
    }

    private function orderFor(Branch $branch, User $user): Order
    {
        return Order::create(['orderable_type' => Branch::class, 'orderable_id' => $branch->id, 'user_id' => $user->id]);
    }

    public function test_customer_order_routes_stay_in_url_business(): void
    {
        $orderB = $this->orderFor($this->branchB, $this->customer);
        Sanctum::actingAs($this->customer, [], 'sanctum');
        // own order, but under another business's URL
        $this->getJson("/api/webapp/business/{$this->bizA->id}/branches/{$this->branchA->id}/orders/{$orderB->id}")
            ->assertNotFound();
        $this->getJson("/api/webapp/business/{$this->bizB->id}/branches/{$this->branchB->id}/orders/{$orderB->id}")
            ->assertOk()->assertJsonPath('id', $orderB->id);
    }

    public function test_customer_cross_business_order_history_still_works(): void
    {
        $this->orderFor($this->branchA, $this->customer);
        $this->orderFor($this->branchB, $this->customer);
        Sanctum::actingAs($this->customer, [], 'sanctum');
        $data = $this->getJson("/api/users/{$this->customer->id}/orders")->assertOk()->json('data');
        $this->assertCount(2, $data);
    }

    public function test_categories_and_items_backfill_from_menu_and_parent(): void
    {
        $menu = Menu::create(['business_id' => $this->bizA->id]);
        $top = DB::table('categories')->insertGetId(['menu_id' => $menu->id]);
        $child = DB::table('categories')->insertGetId(['parent_id' => $top]);
        $grandchild = DB::table('categories')->insertGetId(['parent_id' => $child]);
        $feature = DB::table('categories')->insertGetId(['type' => 'features']);
        $item = DB::table('items')->insertGetId(['category_id' => $grandchild]);

        (require base_path('database/migrations/2026_12_06_000003_backfill_business_id_on_categories_and_items.php'))->up();

        foreach ([$top, $child, $grandchild] as $id) {
            $this->assertSame($this->bizA->id, (int) DB::table('categories')->where('id', $id)->value('business_id'));
        }
        $this->assertNull(DB::table('categories')->where('id', $feature)->value('business_id'), 'feature stays global');
        $this->assertSame($this->bizA->id, (int) DB::table('items')->where('id', $item)->value('business_id'));
    }
}
