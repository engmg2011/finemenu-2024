<?php

namespace Tests\Feature;

use App\Constants\BusinessStatus;
use App\Constants\ConfigurationConstants as C;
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

/**
 * Business lifecycle: suspended / closed businesses are blocked on public, staff and generic
 * routes; only platform admins change the status, and they are never blocked.
 */
class BusinessStatusTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach ([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $this->business = Business::create(['name' => 'Biz', 'user_id' => $this->owner->id, 'slug' => 'biz']);
        $this->owner->update(['business_id' => $this->business->id]);
        $menu = Menu::create(['slug' => 'menu', 'business_id' => $this->business->id, 'user_id' => $this->owner->id]);
        Branch::create(['business_id' => $this->business->id, 'menu_id' => $menu->id, 'slug' => 'branch-x']);
        $this->business->setConfig(C::TIMEZONE, 'Asia/Kuwait');
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.dev', 'password' => bcrypt('secret-123')]);
        $this->admin->assignRole(RolesConstants::ADMIN);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function setStatus(string $status): void
    {
        $this->business->forceFill(['status' => $status])->save();
    }

    private function publicGet()
    {
        return $this->getJson("/api/business/{$this->business->id}/config");
    }

    private function staffRead()
    {
        return $this->getJson("/api/business/{$this->business->id}/menus");
    }

    private function staffWrite()
    {
        return $this->postJson("/api/business/{$this->business->id}/config",
            ['configurations' => [['key' => C::TIMEZONE, 'value' => 'Europe/London']]]);
    }

    public function test_new_and_existing_businesses_are_active_and_usable(): void
    {
        $this->assertSame(BusinessStatus::ACTIVE, $this->business->fresh()->status);
        $this->publicGet()->assertOk();
        $this->getJson('/api/webapp/branches/branch-x')->assertStatus(200);
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->staffRead()->assertOk();
        $this->staffWrite()->assertOk();
    }

    public function test_suspended_business_public_blocked_staff_read_only(): void
    {
        $this->setStatus(BusinessStatus::SUSPENDED);

        $this->publicGet()->assertForbidden()->assertJsonPath('code', 'business_suspended');
        $this->getJson("/api/webapp/business/{$this->business->id}/branches")->assertForbidden();
        $this->getJson('/api/webapp/branches/branch-x')->assertForbidden();

        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->staffRead()->assertOk();
        $this->staffWrite()->assertForbidden()->assertJsonPath('code', 'business_suspended');
        // Generic routes (tenant from the user) are blocked for writes too
        $this->postJson('/api/prices/999999/delete')->assertForbidden()->assertJsonPath('code', 'business_suspended');
        $this->assertSame('Asia/Kuwait', $this->business->fresh()->getConfig(C::TIMEZONE));
    }

    public function test_closed_business_is_gone_for_public_and_blocked_for_staff(): void
    {
        $this->setStatus(BusinessStatus::CLOSED);
        $this->publicGet()->assertNotFound();
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->staffRead()->assertForbidden()->assertJsonPath('code', 'business_closed');
        $this->staffWrite()->assertForbidden();
    }

    public function test_admins_are_never_blocked(): void
    {
        $this->setStatus(BusinessStatus::CLOSED);
        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->publicGet()->assertOk();
        $this->staffRead()->assertOk();
        $this->staffWrite()->assertOk();
    }

    public function test_public_business_list_hides_blocked_businesses(): void
    {
        $ids = fn() => collect($this->getJson('/api/webapp/business')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($this->business->id, $ids());
        $this->setStatus(BusinessStatus::SUSPENDED);
        $this->assertNotContains($this->business->id, $ids());
    }

    public function test_only_admins_change_status(): void
    {
        $url = "/api/admin/businesses/{$this->business->id}/status";
        $this->postJson($url, ['status' => 'suspended'])->assertUnauthorized();
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->postJson($url, ['status' => 'active'])->assertForbidden();
        // Mass assignment through the business update route can't change it either
        $this->postJson("/api/business/{$this->business->id}", ['name' => 'Biz', 'status' => 'closed']);
        $this->business->update(['status' => 'closed']);
        $this->assertSame(BusinessStatus::ACTIVE, $this->business->fresh()->status);

        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->postJson($url, ['status' => 'frozen'])->assertStatus(422);
        $this->postJson($url, ['status' => 'suspended', 'reason' => 'Unpaid invoice'])->assertOk()
            ->assertJsonPath('status', 'suspended')->assertJsonPath('reason', 'Unpaid invoice');
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'suspended');
        $fresh = $this->business->fresh();
        $this->assertNotNull($fresh->status_changed_at);
        $this->assertArrayNotHasKey('status_reason', $fresh->toArray(), 'internal reason is not shown to the business');

        $this->postJson($url, ['status' => 'active'])->assertOk();
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->staffWrite()->assertOk();
    }
}
