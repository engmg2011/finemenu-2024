<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Menu;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** /api/business (list, create, show, update, delete) is for platform admins; the public directory isn't. */
class BusinessAdminRoutesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $owner;
    private Business $business;
    private Business $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach ([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.dev', 'password' => bcrypt('secret-123')]);
        $this->admin->assignRole(RolesConstants::ADMIN);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $this->business = Business::create(['name' => 'Sea View', 'user_id' => $this->owner->id, 'slug' => 'sea-view', 'type' => 'chalet']);
        $this->owner->update(['business_id' => $this->business->id]);
        $otherOwner = User::create(['name' => 'Other', 'email' => 'other@test.dev', 'password' => bcrypt('secret-123')]);
        $this->other = Business::create(['name' => 'Burger Hub', 'user_id' => $otherOwner->id, 'slug' => 'burger-hub', 'type' => 'restaurant']);
        foreach ([$this->business, $this->other] as $business) {
            $menu = Menu::create(['slug' => "m-{$business->slug}", 'business_id' => $business->id, 'user_id' => $business->user_id]);
            Branch::create(['business_id' => $business->id, 'menu_id' => $menu->id, 'slug' => "b-{$business->slug}"]);
        }
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_owners_can_not_list_show_create_update_or_delete_businesses(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $id = $this->business->id;
        $this->getJson('/api/business')->assertForbidden();
        $this->getJson("/api/business/$id")->assertForbidden();
        $this->postJson('/api/business', ['name' => 'Second', 'type' => 'chalet'])->assertForbidden();
        $this->postJson("/api/business/$id", ['name' => 'Renamed'])->assertForbidden();
        $this->postJson("/api/business/$id/delete")->assertForbidden();
        $this->getJson("/api/business/$id/delete")->assertForbidden();
        $this->assertSame('Sea View', $this->business->fresh()->name);
        $this->assertSame(2, Business::count());

        // The owner's dashboard still works for the business's own data
        $this->getJson("/api/business/$id/menus")->assertOk();
        $this->getJson("/api/business/$id/subscription")->assertOk();
    }

    public function test_admin_lists_every_business_and_updates_any(): void
    {
        Sanctum::actingAs($this->admin, [], 'sanctum');
        $ids = collect($this->getJson('/api/business')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$this->business->id, $this->other->id], $ids);
        $this->assertSame([$this->other->id], collect($this->getJson('/api/business?type=restaurant')->json('data'))->pluck('id')->all());
        $this->assertSame([$this->business->id], collect($this->getJson('/api/business?search=sea')->json('data'))->pluck('id')->all());

        $this->getJson("/api/business/{$this->other->id}")->assertOk()->assertJsonPath('id', $this->other->id);
        $this->postJson("/api/business/{$this->other->id}", ['name' => 'Burger House'])->assertOk();
        $this->assertSame('Burger House', $this->other->fresh()->name);
    }

    public function test_public_business_directory_stays_open(): void
    {
        $ids = collect($this->getJson('/api/webapp/business')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$this->business->id, $this->other->id], $ids);
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->getJson('/api/webapp/business')->assertOk();
    }
}
