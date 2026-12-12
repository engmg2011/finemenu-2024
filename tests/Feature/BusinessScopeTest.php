<?php

namespace Tests\Feature;

use App\Constants\CategoryTypes;
use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Setting;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/**
 * Business routes stay inside the caller's business: the business id in the URL
 * (whatever the parameter is called), branches in the URL, business/branch updates,
 * settings and invoice writes.
 */
class BusinessScopeTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private Business $bizA;
    private Business $bizB;
    private Branch $branchA;
    private Branch $branchB;
    private User $ownerA;
    private User $ownerB;
    private User $driverA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER, RolesConstants::DRIVER]);

        $this->ownerA = $this->makeUser('owner-a@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $this->ownerB = $this->makeUser('owner-b@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $this->bizA = Business::create(['name' => 'A', 'user_id' => $this->ownerA->id]);
        $this->bizB = Business::create(['name' => 'B', 'user_id' => $this->ownerB->id]);
        $this->ownerA->update(['business_id' => $this->bizA->id]);
        $this->ownerB->update(['business_id' => $this->bizB->id]);
        $this->branchA = Branch::create(['business_id' => $this->bizA->id, 'slug' => 'a1']);
        $this->branchB = Branch::create(['business_id' => $this->bizB->id, 'slug' => 'b1']);
        $this->driverA = $this->makeUser('driver-a@test.dev', $this->bizA->id, RolesConstants::DRIVER);
    }

    private function actingAs_(User $user): void
    {
        Sanctum::actingAs($user, [], 'sanctum');
    }

    private function grant(User $user, string $permission): void
    {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }

    // ---- business id under any parameter name ------------------------------

    public function test_cannot_read_or_update_other_business_by_id(): void
    {
        $this->actingAs_($this->ownerA);
        $this->getJson("/api/business/{$this->bizB->id}")->assertForbidden();
        $this->postJson("/api/business/{$this->bizB->id}", ['name' => 'Hacked'])->assertForbidden();
        $fresh = $this->bizB->fresh();
        $this->assertSame('B', $fresh->name);
        $this->assertSame($this->ownerB->id, (int) $fresh->user_id);
    }

    public function test_business_update_is_admin_only_and_never_changes_owner(): void
    {
        $this->actingAs_($this->driverA);
        $this->postJson("/api/business/{$this->bizA->id}", ['name' => 'By driver'])->assertForbidden();

        // Not even the business's own staff with the update permission, nor its owner
        $this->grant($this->driverA, "branch.{$this->branchA->id}.business.update");
        $this->postJson("/api/business/{$this->bizA->id}", ['name' => 'By driver'])->assertForbidden();
        $this->actingAs_($this->ownerA);
        $this->postJson("/api/business/{$this->bizA->id}", ['name' => 'By owner'])->assertForbidden();

        $admin = $this->makeUser('admin-update@test.dev', null, RolesConstants::ADMIN);
        $this->actingAs_($admin);
        $this->postJson("/api/business/{$this->bizA->id}", ['name' => 'Renamed', 'user_id' => $this->driverA->id])
            ->assertOk();
        $fresh = $this->bizA->fresh();
        $this->assertSame('Renamed', $fresh->name);
        $this->assertSame($this->ownerA->id, (int) $fresh->user_id);
    }

    public function test_admin_passes_the_business_check(): void
    {
        $admin = $this->makeUser('admin@test.dev', null, RolesConstants::ADMIN);
        $this->actingAs_($admin);
        $catB = Category::create(['business_id' => $this->bizB->id]);
        $this->getJson("/api/business/{$this->bizB->id}/categories/{$catB->id}/settings")->assertOk();
    }

    // ---- branch in URL must belong to the business ---------------------------

    public function test_other_business_branch_under_own_business_is_404(): void
    {
        $this->actingAs_($this->ownerA);
        $this->getJson("/api/business/{$this->bizA->id}/branches/{$this->branchB->id}")->assertNotFound();
        $this->postJson("/api/business/{$this->bizA->id}/branches/{$this->branchB->id}", ['slug' => 'stolen'])
            ->assertNotFound();
        $fresh = $this->branchB->fresh();
        $this->assertSame($this->bizB->id, (int) $fresh->business_id);
        $this->assertSame('b1', $fresh->slug);
    }

    // ---- settings --------------------------------------------------------------

    private function setSettings(string $url)
    {
        return $this->postJson($url, ['settings' => [['key' => 'k', 'data' => ['v' => 1]]]]);
    }

    public function test_cannot_set_settings_of_other_business(): void
    {
        $catB = Category::create(['business_id' => $this->bizB->id]);
        $this->actingAs_($this->ownerA);
        $this->setSettings("/api/business/{$this->bizB->id}/settings/set")->assertForbidden();
        $this->setSettings("/api/business/{$this->bizA->id}/branches/{$this->branchB->id}/settings/set")->assertNotFound();
        // The tenant scope hides category B entirely, so it is "no data found" (400) like any missing model
        $this->setSettings("/api/business/{$this->bizA->id}/categories/{$catB->id}/settings/set")->assertStatus(400);
        $this->assertSame(0, Setting::count());
    }

    public function test_owner_sets_own_settings_but_staff_needs_permission(): void
    {
        $catA = Category::create(['business_id' => $this->bizA->id]);
        $this->actingAs_($this->ownerA);
        $this->setSettings("/api/business/{$this->bizA->id}/categories/{$catA->id}/settings/set")->assertOk();

        $this->actingAs_($this->driverA);
        $this->setSettings("/api/business/{$this->bizA->id}/categories/{$catA->id}/settings/set")->assertForbidden();
        $this->getJson("/api/business/{$this->bizA->id}/categories/{$catA->id}/settings")->assertOk();
    }

    public function test_setting_of_another_model_cannot_be_reparented(): void
    {
        $itemA = Item::create(['category_id' => Category::create(['business_id' => $this->bizA->id])->id]);
        $foreign = Setting::create(['key' => 'secret', 'data' => ['x' => 1], 'settable_type' => Business::class,
            'settable_id' => $this->bizB->id, 'user_id' => $this->ownerB->id]);

        $this->actingAs_($this->ownerA);
        $this->postJson("/api/business/{$this->bizA->id}/items/{$itemA->id}/settings/{$foreign->id}",
            ['key' => 'secret', 'data' => ['x' => 2]])->assertStatus(400);
        $fresh = $foreign->fresh();
        $this->assertSame(Business::class, $fresh->settable_type);
        $this->assertSame(['x' => 1], $fresh->data);
    }

    public function test_category_and_item_settings_routes_use_the_right_ids(): void
    {
        // Burn ids so business, category, item and setting ids all differ
        foreach (range(1, 3) as $i) Category::create(['business_id' => $this->bizB->id]);
        $catA = Category::create(['business_id' => $this->bizA->id]);
        $itemA = Item::create(['category_id' => $catA->id]);
        foreach (range(1, 5) as $i) Setting::create(['key' => "pad$i", 'settable_type' => Business::class,
            'settable_id' => $this->bizB->id, 'user_id' => $this->ownerB->id]);
        $catSetting = Setting::create(['key' => 'c', 'data' => ['v' => 1], 'settable_type' => Category::class,
            'settable_id' => $catA->id, 'user_id' => $this->ownerA->id]);
        $itemSetting = Setting::create(['key' => 'i', 'data' => ['v' => 1], 'settable_type' => Item::class,
            'settable_id' => $itemA->id, 'user_id' => $this->ownerA->id]);

        $this->actingAs_($this->ownerA);
        $base = "/api/business/{$this->bizA->id}";
        $this->postJson("$base/items/{$itemA->id}/settings/{$itemSetting->id}", ['key' => 'i', 'data' => ['v' => 2]])
            ->assertOk();
        $this->assertSame(['v' => 2], $itemSetting->fresh()->data);

        $this->postJson("$base/items/{$itemA->id}/settings", ['key' => 'new', 'data' => ['v' => 3]])->assertOk();
        $this->assertTrue(Setting::where(['settable_type' => Item::class, 'settable_id' => $itemA->id, 'key' => 'new'])->exists());

        $this->getJson("$base/categories/{$catA->id}/settings/{$catSetting->id}/delete")->assertOk();
        $this->assertNull($catSetting->fresh());
        $this->assertSame(5, Setting::where('settable_type', Business::class)->count());
    }

    public function test_feature_category_settings_are_admin_only_to_change(): void
    {
        $feature = Category::create(['type' => CategoryTypes::FEATURES]);
        $this->actingAs_($this->ownerA);
        $this->setSettings("/api/features/categories/{$feature->id}/settings/set")->assertForbidden();

        $admin = $this->makeUser('admin@test.dev', null, RolesConstants::ADMIN);
        $this->actingAs_($admin);
        $this->setSettings("/api/features/categories/{$feature->id}/settings/set")->assertOk();
    }

    public function test_feature_category_settings_stay_public_to_read(): void
    {
        $feature = Category::create(['type' => CategoryTypes::FEATURES]);
        $this->getJson("/api/features/categories/{$feature->id}/settings")->assertOk();
    }

    public function test_global_settings_listing_is_admin_only(): void
    {
        $this->actingAs_($this->ownerA);
        $this->getJson('/api/settings')->assertForbidden();
    }

    // ---- invoices ----------------------------------------------------------------

    private function invoice(Branch $branch): Invoice
    {
        return Invoice::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id,
            'amount' => 10, 'note' => 'original', 'reference_id' => uniqid()]);
    }

    public function test_cannot_update_or_delete_invoice_of_other_business(): void
    {
        $invB = $this->invoice($this->branchB);
        $this->actingAs_($this->ownerA);
        $base = "/api/business/{$this->bizA->id}/branches/{$this->branchA->id}/invoices/{$invB->id}";
        $this->postJson($base, ['note' => 'hacked'])->assertNotFound();
        $this->postJson("$base/delete")->assertNotFound();
        $this->assertSame('original', $invB->fresh()->note);
    }

    public function test_invoice_update_needs_permission_and_cannot_move_business(): void
    {
        $invA = $this->invoice($this->branchA);
        $url = "/api/business/{$this->bizA->id}/branches/{$this->branchA->id}/invoices/{$invA->id}";

        $this->actingAs_($this->driverA);
        $this->postJson($url, ['note' => 'by driver'])->assertForbidden();

        $this->actingAs_($this->ownerA);
        $this->postJson($url, ['note' => 'edited', 'business_id' => $this->bizB->id, 'branch_id' => $this->branchB->id])
            ->assertOk();
        $fresh = $invA->fresh();
        $this->assertSame('edited', $fresh->note);
        $this->assertSame($this->bizA->id, (int) $fresh->business_id);
        $this->assertSame($this->branchA->id, (int) $fresh->branch_id);
    }
}
