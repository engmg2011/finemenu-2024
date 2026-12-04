<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Area;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Holiday;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Seat;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/**
 * BelongsToTenant: automatic per-business filtering while a tenant is set.
 */
class TenantScopeTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private Business $bizA;
    private Business $bizB;
    private User $ownerA;
    private Category $catA;
    private Category $catB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema([RolesConstants::BUSINESS_OWNER]);
        $this->ownerA = $this->makeUser('owner-a@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $ownerB = $this->makeUser('owner-b@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $this->bizA = Business::create(['name' => 'A', 'user_id' => $this->ownerA->id]);
        $this->bizB = Business::create(['name' => 'B', 'user_id' => $ownerB->id]);
        $this->ownerA->update(['business_id' => $this->bizA->id]);
        Branch::create(['business_id' => $this->bizA->id, 'slug' => 'a1']);
        Branch::create(['business_id' => $this->bizB->id, 'slug' => 'b1']);
        $this->catA = Category::create(['business_id' => $this->bizA->id]);
        $this->catB = Category::create(['business_id' => $this->bizB->id]);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function expectHttp(int $status, callable $fn): void
    {
        try {
            $fn();
            $this->fail("expected HTTP $status");
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    // ---- the scope ------------------------------------------------------------------

    public function test_without_tenant_nothing_is_filtered(): void
    {
        $this->assertSame(2, Branch::count());
    }

    public function test_tenant_sees_only_own_rows(): void
    {
        TenantContext::set($this->bizA->id);
        $this->assertSame(['a1'], Branch::pluck('slug')->all());
        $this->assertNull(Category::find($this->catB->id));
        $this->assertNotNull(Category::find($this->catA->id));
        $this->assertSame(2, Branch::withoutTenantScope()->count());
        $this->assertSame(2, TenantContext::withoutTenant(fn() => Branch::count()));
        $this->assertSame($this->bizA->id, TenantContext::id(), 'restored after withoutTenant');
    }

    public function test_new_rows_get_the_tenant(): void
    {
        TenantContext::set($this->bizA->id);
        $menu = Menu::create([]);
        $this->assertSame($this->bizA->id, (int) $menu->business_id);
    }

    public function test_writes_to_another_business_are_refused(): void
    {
        TenantContext::set($this->bizA->id);
        $this->expectHttp(403, fn() => Menu::create(['business_id' => $this->bizB->id]));
        $foreign = Branch::withoutTenantScope()->where('slug', 'b1')->first();
        $this->expectHttp(403, fn() => $foreign->update(['slug' => 'hacked']));
        $own = Branch::first();
        $this->expectHttp(403, fn() => $own->update(['business_id' => $this->bizB->id]));
        TenantContext::clear();
        $this->assertSame(['a1', 'b1'], Branch::orderBy('slug')->pluck('slug')->all());
        $this->assertSame(1, Branch::where('business_id', $this->bizB->id)->count());
    }

    // ---- items --------------------------------------------------------------------

    public function test_item_takes_business_from_category_and_cannot_join_foreign_category(): void
    {
        $item = Item::create(['category_id' => $this->catB->id]);
        $this->assertSame($this->bizB->id, (int) $item->business_id, 'no tenant: from category');

        TenantContext::set($this->bizA->id);
        $own = Item::create(['category_id' => $this->catA->id]);
        $this->assertSame($this->bizA->id, (int) $own->business_id);
        $this->expectHttp(404, fn() => Item::create(['category_id' => $this->catB->id]));
        $this->expectHttp(404, fn() => $own->update(['category_id' => $this->catB->id]));
        $this->assertSame($this->catA->id, (int) $own->fresh()->category_id);
    }

    public function test_items_migration_backfills_business_from_category_or_menu(): void
    {
        Schema::drop('items');
        Schema::create('items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('category_id')->nullable(); $t->timestamps();
        });
        $menu = Menu::create(['business_id' => $this->bizB->id]);
        $legacyCat = Category::create(['menu_id' => $menu->id]); // no business_id, only via menu
        $i1 = DB::table('items')->insertGetId(['category_id' => $this->catA->id]);
        $i2 = DB::table('items')->insertGetId(['category_id' => $legacyCat->id]);
        $i3 = DB::table('items')->insertGetId(['category_id' => null]);

        (require base_path('database/migrations/2026_12_06_000001_add_business_id_to_items_table.php'))->up();

        $this->assertSame($this->bizA->id, (int) DB::table('items')->where('id', $i1)->value('business_id'));
        $this->assertSame($this->bizB->id, (int) DB::table('items')->where('id', $i2)->value('business_id'));
        $this->assertNull(DB::table('items')->where('id', $i3)->value('business_id'));
    }

    // ---- endpoints that had no ownership checks are now covered --------------------

    public function test_cannot_read_update_or_delete_other_business_category(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $base = "/api/business/{$this->bizA->id}/categories/{$this->catB->id}";
        $this->assertStringNotContainsString('"id":' . $this->catB->id, $this->getJson($base)->getContent());
        $this->postJson($base, ['sort' => 99]);
        $this->postJson("$base/delete");
        $fresh = Category::find($this->catB->id);
        $this->assertNotNull($fresh, 'category B still exists');
        $this->assertNull($fresh->sort);
    }

    public function test_cannot_delete_other_business_holiday(): void
    {
        $holB = Holiday::create(['business_id' => $this->bizB->id]);
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->postJson("/api/business/{$this->bizA->id}/holidays/{$holB->id}/delete");
        $this->assertNotNull(Holiday::find($holB->id));
    }

    // ---- slice 2: 404 instead of 500 ----------------------------------------------------

    public function test_records_of_other_business_are_404_not_500(): void
    {
        $itemB = Item::create(['category_id' => $this->catB->id]);
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $base = "/api/business/{$this->bizA->id}";
        $this->postJson("$base/categories/{$this->catB->id}", ['sort' => 5])->assertNotFound();
        $this->postJson("$base/categories/{$this->catB->id}/delete")->assertNotFound();
        $this->postJson("$base/items/{$itemB->id}", ['sort' => 5])->assertNotFound();
        $this->postJson("$base/categories/999999", ['sort' => 5])->assertNotFound();
        $this->assertNotNull(Category::find($this->catB->id));
    }

    // ---- slice 2: orders and seats carry business_id -------------------------------------

    public function test_order_business_follows_its_branch(): void
    {
        $branchB = Branch::where('slug', 'b1')->first();
        $order = Order::create(['orderable_type' => Branch::class, 'orderable_id' => $branchB->id]);
        $this->assertSame($this->bizB->id, (int) $order->business_id, 'no tenant: from branch');

        $bizOrder = Order::create(['orderable_type' => Business::class, 'orderable_id' => $this->bizA->id]);
        $this->assertSame($this->bizA->id, (int) $bizOrder->business_id);

        TenantContext::set($this->bizA->id);
        $branchA = Branch::where('slug', 'a1')->first();
        $own = Order::create(['orderable_type' => Branch::class, 'orderable_id' => $branchA->id]);
        $this->assertSame($this->bizA->id, (int) $own->business_id);
        $this->expectHttp(404, fn() => Order::create(['orderable_type' => Branch::class, 'orderable_id' => $branchB->id]));
        $this->assertNull(Order::find($order->id), 'B order hidden from A');
    }

    public function test_seat_business_follows_its_area(): void
    {
        $areaA = Area::create(['business_id' => $this->bizA->id]);
        $areaB = Area::create(['business_id' => $this->bizB->id]);
        $seatB = Seat::create(['area_id' => $areaB->id]);
        $this->assertSame($this->bizB->id, (int) $seatB->business_id);

        TenantContext::set($this->bizA->id);
        $seatA = Seat::create(['area_id' => $areaA->id]);
        $this->assertSame($this->bizA->id, (int) $seatA->business_id);
        $this->expectHttp(404, fn() => Seat::create(['area_id' => $areaB->id]));
        $this->expectHttp(404, fn() => $seatA->update(['area_id' => $areaB->id]));
        $this->assertNull(Seat::find($seatB->id));
    }

    public function test_orders_and_seats_migration_backfills_business(): void
    {
        foreach (['orders', 'seats'] as $table) Schema::drop($table);
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->string('orderable_type')->nullable(); $t->unsignedBigInteger('orderable_id')->nullable(); $t->timestamps();
        });
        Schema::create('seats', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('area_id')->nullable();
        });
        $branchB = Branch::where('slug', 'b1')->first();
        $areaA = Area::create(['business_id' => $this->bizA->id]);
        $o1 = DB::table('orders')->insertGetId(['orderable_type' => Branch::class, 'orderable_id' => $branchB->id]);
        $o2 = DB::table('orders')->insertGetId(['orderable_type' => Business::class, 'orderable_id' => $this->bizA->id]);
        $o3 = DB::table('orders')->insertGetId(['orderable_type' => 'App\\Models\\Package', 'orderable_id' => 1]);
        $s1 = DB::table('seats')->insertGetId(['area_id' => $areaA->id]);

        (require base_path('database/migrations/2026_12_06_000002_add_business_id_to_orders_and_seats_tables.php'))->up();

        $this->assertSame($this->bizB->id, (int) DB::table('orders')->where('id', $o1)->value('business_id'));
        $this->assertSame($this->bizA->id, (int) DB::table('orders')->where('id', $o2)->value('business_id'));
        $this->assertNull(DB::table('orders')->where('id', $o3)->value('business_id'));
        $this->assertSame($this->bizA->id, (int) DB::table('seats')->where('id', $s1)->value('business_id'));
    }

    public function test_tenant_is_cleared_after_the_request(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson("/api/business/{$this->bizA->id}/categories/{$this->catA->id}");
        $this->assertNull(TenantContext::id());
        $this->assertSame(2, Category::count());
    }
}
