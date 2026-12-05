<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\Menu;
use App\Models\Plan;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Plans and business subscriptions: admin management, owner view, legacy backfill, isolation. */
class BillingPlansTest extends TestCase
{
    use RefreshDatabase;

    private Business $bizA;
    private Business $bizB;
    private User $ownerA;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach ([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        [$this->bizA, $this->ownerA] = $this->makeBusiness('a');
        [$this->bizB] = $this->makeBusiness('b');
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.dev', 'password' => bcrypt('secret-123')]);
        $this->admin->assignRole(RolesConstants::ADMIN);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function makeBusiness(string $tag): array
    {
        $owner = User::create(['name' => "Owner $tag", 'email' => "owner-$tag@test.dev", 'password' => bcrypt('secret-123')]);
        $owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $business = Business::create(['name' => "Biz $tag", 'user_id' => $owner->id, 'slug' => "biz-$tag"]);
        $owner->update(['business_id' => $business->id]);
        $menu = Menu::create(['slug' => "menu-$tag", 'business_id' => $business->id, 'user_id' => $owner->id]);
        Branch::create(['business_id' => $business->id, 'menu_id' => $menu->id, 'slug' => "branch-$tag"]);
        return [$business, $owner];
    }

    private function pro(): Plan
    {
        return Plan::create(['slug' => 'pro', 'name' => 'Pro', 'price' => 19.99, 'currency' => 'USD', 'interval' => 'month',
            'limits' => ['branches' => 3, 'staff' => 10], 'features' => ['orders', 'reservations'],
            'provider_ids' => ['paypal' => 'P-123']]);
    }

    public function test_migration_put_existing_businesses_on_the_free_legacy_plan(): void
    {
        // RefreshDatabase ran the migration before these businesses existed: run its backfill on them
        DB::table('business_subscriptions')->delete();
        DB::table('plans')->delete();
        $migration = require database_path('migrations/2026_12_07_000003_create_plans_and_business_subscriptions.php');
        \Illuminate\Support\Facades\Schema::drop('business_subscriptions');
        \Illuminate\Support\Facades\Schema::drop('plans');
        $migration->up();

        $legacy = Plan::where('slug', Plan::LEGACY)->firstOrFail();
        $this->assertSame('0.000', $legacy->price);
        $this->assertFalse($legacy->is_public);
        $this->assertNull($legacy->limit('branches'));
        $this->assertTrue($legacy->hasFeature('anything'));
        foreach ([$this->bizA, $this->bizB] as $business) {
            $subscription = $business->fresh()->subscription;
            $this->assertSame($legacy->id, $subscription->plan_id);
            $this->assertSame(BusinessSubscription::ACTIVE, $subscription->status);
            $this->assertNull($subscription->endsAt(), 'legacy never expires');
        }
    }

    public function test_public_pricing_lists_active_public_plans_without_gateway_ids(): void
    {
        $this->pro();
        Plan::create(['slug' => 'hidden', 'name' => 'Hidden', 'price' => 1, 'is_public' => false]);
        Plan::create(['slug' => 'retired', 'name' => 'Retired', 'price' => 1, 'is_active' => false]);
        $response = $this->getJson('/api/plans')->assertOk();
        $this->assertSame(['pro'], collect($response->json())->pluck('slug')->all());
        $this->assertStringNotContainsString('P-123', $response->getContent());
    }

    public function test_only_admins_manage_plans_and_input_is_validated(): void
    {
        $this->postJson('/api/admin/plans', ['slug' => 'x', 'name' => 'X', 'price' => 1])->assertUnauthorized();
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->postJson('/api/admin/plans', ['slug' => 'x', 'name' => 'X', 'price' => 1])->assertForbidden();

        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->postJson('/api/admin/plans', ['slug' => 'Bad Slug', 'name' => 'X', 'price' => -1,
            'limits' => ['unknown' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors(['slug', 'price', 'limits']);
        $id = $this->postJson('/api/admin/plans', ['slug' => 'starter', 'name' => 'Starter', 'price' => 9,
            'currency' => 'usd', 'limits' => ['branches' => 1], 'provider_ids' => ['paypal' => 'P-9']])
            ->assertCreated()->assertJsonPath('currency', 'USD')->assertJsonPath('provider_ids.paypal', 'P-9')->json('id');
        $this->postJson("/api/admin/plans/$id", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->assertSame(1, Plan::where('slug', 'starter')->value('limits')['branches'] ?? null);
    }

    public function test_admin_assigns_a_plan_and_history_is_kept(): void
    {
        $this->pro();
        $url = "/api/admin/businesses/{$this->bizA->id}/subscriptions";
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->postJson($url, ['plan' => 'pro', 'status' => 'active'])->assertForbidden();

        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->postJson($url, ['plan' => 'nope', 'status' => 'active'])->assertStatus(422);
        $this->postJson($url, ['plan' => 'pro', 'status' => 'trialing'])->assertStatus(422)
            ->assertJsonValidationErrors('trial_ends_at');
        $this->postJson($url, ['plan' => 'pro', 'status' => 'trialing', 'trial_ends_at' => now()->addDays(7)->toDateTimeString()])
            ->assertCreated();
        $this->postJson($url, ['plan' => 'pro', 'status' => 'active', 'current_period_end' => now()->addMonth()->toDateTimeString()])
            ->assertCreated()->assertJsonPath('plan.slug', 'pro');

        $this->assertCount(2, $this->getJson($url)->assertOk()->json());
        $current = $this->bizA->fresh()->subscription;
        $this->assertSame(BusinessSubscription::ACTIVE, $current->status);
        $this->assertTrue($current->endsAt()->isFuture());
        $this->assertNull($this->bizB->fresh()->subscription, 'other business untouched');
    }

    public function test_owner_sees_own_plan_only(): void
    {
        $plan = $this->pro();
        $this->bizA->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active', 'provider' => 'manual',
            'current_period_end' => now()->addMonth()]);
        $this->bizB->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'past_due', 'provider' => 'paypal',
            'provider_subscription_id' => 'I-SECRET']);

        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $response = $this->getJson("/api/business/{$this->bizA->id}/subscription")->assertOk()
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.plan.slug', 'pro')
            ->assertJsonPath('subscription.plan.limits.branches', 3);
        $this->assertStringNotContainsString('P-123', $response->getContent());
        $this->getJson("/api/business/{$this->bizB->id}/subscription")->assertForbidden();

        // Under A's tenant, B's subscriptions are invisible
        TenantContext::run($this->bizA->id, function () {
            $this->assertSame([$this->bizA->id], BusinessSubscription::pluck('business_id')->unique()->values()->all());
        });
    }
}
