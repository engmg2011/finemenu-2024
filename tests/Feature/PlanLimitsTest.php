<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Plan;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Plan limits (branches, staff, items) and modules are enforced on the business's routes. */
class PlanLimitsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private User $admin;
    private Branch $branch;
    private User $employee;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach ([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER, RolesConstants::BRANCH_MANAGER,
                     RolesConstants::SUPERVISOR, RolesConstants::CASHIER, RolesConstants::KITCHEN, RolesConstants::DRIVER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $this->business = Business::create(['name' => 'Biz', 'user_id' => $this->owner->id, 'slug' => 'biz']);
        $this->owner->update(['business_id' => $this->business->id, 'dashboard_access' => true]);
        $menu = Menu::create(['slug' => 'menu', 'business_id' => $this->business->id, 'user_id' => $this->owner->id]);
        $this->branch = Branch::create(['business_id' => $this->business->id, 'menu_id' => $menu->id, 'slug' => 'branch']);
        $category = Category::create(['user_id' => $this->owner->id, 'menu_id' => $menu->id,
            'business_id' => $this->business->id, 'type' => 'product']);
        Item::create(['category_id' => $category->id, 'user_id' => $this->owner->id, 'business_id' => $this->business->id]);
        $this->employee = User::create(['name' => 'Emp', 'email' => 'emp@test.dev', 'password' => bcrypt('secret-123'),
            'business_id' => $this->business->id, 'is_employee' => true]);
        $this->customer = User::create(['name' => 'Cust', 'email' => 'cust@test.dev', 'password' => bcrypt('secret-123'),
            'business_id' => $this->business->id]);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.dev', 'password' => bcrypt('secret-123')]);
        $this->admin->assignRole(RolesConstants::ADMIN);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function onPlan(?array $limits, ?array $features = null): void
    {
        $plan = Plan::create(['slug' => 'p' . uniqid(), 'name' => 'Plan', 'price' => 5, 'limits' => $limits, 'features' => $features]);
        $this->business->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active', 'provider' => 'manual']);
    }

    private function base(): string
    {
        return "/api/business/{$this->business->id}";
    }

    private function assertPlanBlocked($response, string $code, ?string $what = null): void
    {
        $response->assertForbidden()->assertJsonPath('code', $code);
        if ($what !== null) {
            $response->assertJsonPath($code === 'plan_limit_reached' ? 'limit_key' : 'feature', $what);
        }
    }

    private function assertNotPlanBlocked($response): void
    {
        $this->assertNotContains($response->json('code'), ['plan_limit_reached', 'plan_feature_unavailable'],
            'blocked by the plan: ' . $response->getContent());
    }

    public function test_no_plan_means_no_limits(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->assertNotPlanBlocked($this->postJson("{$this->base()}/branches", ['slug' => 'second']));
        $this->assertNotPlanBlocked($this->postJson("{$this->base()}/items", []));
        $this->assertNotPlanBlocked($this->getJson("{$this->base()}/branches/{$this->branch->id}/reservations"));
    }

    public function test_branch_and_item_limits(): void
    {
        $this->onPlan(['branches' => 1, 'items' => 1]);
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->assertPlanBlocked($this->postJson("{$this->base()}/branches", ['slug' => 'second']), 'plan_limit_reached', 'branches');
        $this->assertPlanBlocked($this->postJson("{$this->base()}/items", []), 'plan_limit_reached', 'items');
        $this->assertSame(1, Branch::withoutGlobalScopes()->where('business_id', $this->business->id)->count());

        // Editing is never limited
        $this->assertNotPlanBlocked($this->postJson("{$this->base()}/branches/{$this->branch->id}", ['sort' => 2]));
    }

    public function test_limit_with_room_passes(): void
    {
        $this->onPlan(['branches' => 2, 'items' => 5, 'staff' => 5]);
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->assertNotPlanBlocked($this->postJson("{$this->base()}/branches", ['slug' => 'second']));
    }

    public function test_staff_limit_counts_employees_not_owner_or_customers(): void
    {
        $this->onPlan(['staff' => 1]); // the employee uses it; owner and customer don't count
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $users = "{$this->base()}/users";
        $this->assertPlanBlocked($this->postJson($users, ['name' => 'New', 'email' => 'n@test.dev',
            'password' => 'secret-123', 'is_employee' => true]), 'plan_limit_reached', 'staff');
        // Turning a customer into staff is adding staff
        $this->assertPlanBlocked($this->postJson("$users/{$this->customer->id}", ['dashboard_access' => 'true']),
            'plan_limit_reached', 'staff');
        // Non-staff users and edits of existing staff are not limited
        $this->assertNotPlanBlocked($this->postJson($users, ['name' => 'Cust2', 'email' => 'c2@test.dev', 'password' => 'secret-123']));
        $this->assertNotPlanBlocked($this->postJson("$users/{$this->employee->id}", ['is_employee' => true, 'name' => 'Emp 2']));
    }

    public function test_modules_outside_the_plan_are_blocked_for_staff_and_public(): void
    {
        $this->onPlan(null, [Plan::FEATURE_ORDERS]);
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $branch = "{$this->base()}/branches/{$this->branch->id}";
        $this->assertPlanBlocked($this->getJson("$branch/reservations"), 'plan_feature_unavailable', 'reservations');
        $this->assertPlanBlocked($this->getJson("$branch/coupons"), 'plan_feature_unavailable', 'coupons');
        $this->assertPlanBlocked($this->getJson("{$this->base()}/landing-pages/home"), 'plan_feature_unavailable', 'landing_pages');
        $this->assertNotPlanBlocked($this->getJson("$branch/orders"));
        $this->assertNotPlanBlocked($this->getJson("{$this->base()}/menus"));

        // Public / customer routes of the business
        $this->app['auth']->forgetGuards();
        $this->assertPlanBlocked($this->getJson("/api/webapp/business/{$this->business->id}/branches/{$this->branch->id}/reservations/filter?"
            . http_build_query(['from' => '2026-01-01 00:00:00', 'to' => '2026-01-02 00:00:00'])),
            'plan_feature_unavailable', 'reservations');
    }

    public function test_admins_are_not_limited(): void
    {
        $this->onPlan(['branches' => 1], []);
        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->assertNotPlanBlocked($this->postJson("{$this->base()}/branches", ['slug' => 'second']));
        $this->assertNotPlanBlocked($this->getJson("{$this->base()}/branches/{$this->branch->id}/reservations"));
    }

    public function test_subscription_endpoint_reports_usage(): void
    {
        $this->onPlan(['branches' => 3, 'staff' => 10]);
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->getJson("{$this->base()}/subscription")->assertOk()
            ->assertJsonPath('usage.branches', ['limit' => 3, 'used' => 1])
            ->assertJsonPath('usage.staff', ['limit' => 10, 'used' => 1])
            ->assertJsonPath('usage.items', ['limit' => null, 'used' => 1]);
    }

    public function test_plan_features_are_validated(): void
    {
        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->postJson('/api/admin/plans', ['slug' => 'x', 'name' => 'X', 'price' => 1, 'features' => ['teleport']])
            ->assertStatus(422)->assertJsonValidationErrors('features.0');
    }
}
