<?php

namespace Tests\Feature;

use App\Billing\BillingLifecycle;
use App\Constants\BusinessStatus;
use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\Menu;
use App\Models\Plan;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A business whose subscription lapses (trial over, payment failed, cancelled period over) gets
 * grace days, then saas:enforce-billing suspends it; it is reactivated once covered again.
 * Suspensions an admin set are never lifted.
 */
class BillingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private User $admin;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        config(['saas.grace_days' => 7]);
        \Illuminate\Support\Facades\Notification::fake();
        foreach ([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $this->business = $this->makeBusiness('biz', $this->owner);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.dev', 'password' => bcrypt('secret-123')]);
        $this->admin->assignRole(RolesConstants::ADMIN);
        $this->plan = Plan::create(['slug' => 'pro', 'name' => 'Pro', 'price' => 19]);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function makeBusiness(string $slug, User $owner): Business
    {
        $business = Business::create(['name' => ucfirst($slug), 'user_id' => $owner->id, 'slug' => $slug]);
        $business->forceFill(['status' => BusinessStatus::TRIAL])->save();
        $owner->update(['business_id' => $business->id]);
        $menu = Menu::create(['slug' => "$slug-menu", 'business_id' => $business->id, 'user_id' => $owner->id]);
        Branch::create(['business_id' => $business->id, 'menu_id' => $menu->id, 'slug' => "$slug-branch"]);
        return $business;
    }

    private function subscribe(array $attributes, ?Business $business = null): BusinessSubscription
    {
        return ($business ?? $this->business)->subscriptions()->create($attributes + ['provider' => 'manual']);
    }

    private function enforce(): void
    {
        $this->artisan('saas:enforce-billing')->assertSuccessful();
    }

    private function statusOf(?Business $business = null): string
    {
        return ($business ?? $this->business)->fresh()->status;
    }

    public function test_ended_trial_gets_grace_days_then_is_suspended(): void
    {
        $this->subscribe(['status' => 'trialing', 'trial_ends_at' => now()->subDays(3)]);
        $this->enforce();
        $this->assertSame(BusinessStatus::TRIAL, $this->statusOf(), 'still in the grace period');

        Sanctum::actingAs($this->owner, [], 'sanctum');
        $coverage = $this->getJson("/api/business/{$this->business->id}/subscription")->assertOk()->json('coverage');
        $this->assertSame(BillingLifecycle::GRACE, $coverage['state']);
        $this->assertTrue(now()->addDays(4)->isSameDay($coverage['suspends_at']));

        $this->travel(5)->days();
        $this->artisan('saas:enforce-billing')->expectsOutput('Suspended 1, reactivated 0, reminded 1.')->assertSuccessful();
        $business = $this->business->fresh();
        $this->assertSame(BusinessStatus::SUSPENDED, $business->status);
        $this->assertSame(BillingLifecycle::SUSPEND_REASON, $business->status_reason);
        $this->assertNotNull($business->billing_suspended_at);

        // Staff can still read and pay, but not change anything else
        $base = "/api/business/{$this->business->id}";
        $this->getJson("$base/subscription")->assertOk()->assertJsonPath('coverage.state', BillingLifecycle::LAPSED);
        $this->postJson("$base/branches", ['slug' => 'more'])->assertForbidden()->assertJsonPath('code', 'business_suspended');
        $checkout = $this->postJson("$base/subscription/checkout", ['plan' => 'pro']);
        $this->assertNotSame('business_suspended', $checkout->json('code'), $checkout->getContent());
    }

    public function test_covered_businesses_are_left_alone(): void
    {
        $this->subscribe(['status' => 'trialing', 'trial_ends_at' => now()->addDays(2)]);
        $legacyOwner = User::create(['name' => 'L', 'email' => 'l@test.dev', 'password' => bcrypt('secret-123')]);
        $legacy = $this->makeBusiness('legacy', $legacyOwner); // no subscription: not under billing
        $paypalOwner = User::create(['name' => 'P', 'email' => 'p@test.dev', 'password' => bcrypt('secret-123')]);
        $paypal = $this->makeBusiness('paypal', $paypalOwner);
        // A gateway subscription whose renewal date passed: the gateway reports failures, not us
        $this->subscribe(['plan_id' => $this->plan->id, 'status' => 'active', 'provider' => 'paypal',
            'provider_subscription_id' => 'I-1', 'current_period_end' => now()->subDays(30)], $paypal);

        $this->enforce();
        $this->assertSame(BusinessStatus::TRIAL, $this->statusOf());
        $this->assertSame(BusinessStatus::TRIAL, $this->statusOf($legacy));
        $this->assertSame(BusinessStatus::ACTIVE, $this->statusOf($paypal), 'a paying trial becomes active');
    }

    public function test_past_due_and_cancelled_periods_lapse_after_grace(): void
    {
        $this->business->forceFill(['status' => BusinessStatus::ACTIVE])->save();
        $sub = $this->subscribe(['plan_id' => $this->plan->id, 'status' => 'past_due', 'past_due_at' => now()->subDays(6),
            'current_period_end' => now()->subDays(6)]);
        $this->enforce();
        $this->assertSame(BusinessStatus::ACTIVE, $this->statusOf());
        $this->travel(2)->days();
        $this->enforce();
        $this->assertSame(BusinessStatus::SUSPENDED, $this->statusOf());

        // Cancelled but paid until next week: covered again, so our suspension is lifted
        $sub->forceFill(['status' => 'canceled', 'canceled_at' => now(), 'current_period_end' => now()->addWeek()])->save();
        $this->artisan('saas:enforce-billing')->expectsOutput('Suspended 0, reactivated 1, reminded 0.');
        $this->assertSame(BusinessStatus::ACTIVE, $this->statusOf());

        $this->travel(15)->days(); // a week of paid time plus 7 grace days, and one more
        $this->enforce();
        $this->assertSame(BusinessStatus::SUSPENDED, $this->statusOf());
    }

    public function test_manual_period_end_lapses(): void
    {
        $this->subscribe(['plan_id' => $this->plan->id, 'status' => 'active', 'current_period_end' => now()->subDays(8)]);
        $this->enforce();
        $this->assertSame(BusinessStatus::SUSPENDED, $this->statusOf());
    }

    public function test_admin_giving_a_plan_reactivates_immediately(): void
    {
        $this->subscribe(['status' => 'trialing', 'trial_ends_at' => now()->subDays(10)]);
        $this->enforce();
        $this->assertSame(BusinessStatus::SUSPENDED, $this->statusOf());

        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->getJson("/api/admin/businesses/{$this->business->id}/status")->assertJsonPath('by_billing', true);
        $this->postJson("/api/admin/businesses/{$this->business->id}/subscriptions", ['plan' => 'pro', 'status' => 'active'])
            ->assertCreated();
        $this->assertSame(BusinessStatus::ACTIVE, $this->statusOf());
        $this->assertNull($this->business->fresh()->status_reason);
    }

    public function test_admin_suspensions_and_closures_are_never_lifted(): void
    {
        $this->subscribe(['status' => 'trialing', 'trial_ends_at' => now()->subDays(10)]);
        $this->enforce();

        // The admin takes over a billing suspension (e.g. for abuse): billing no longer owns it
        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->postJson("/api/admin/businesses/{$this->business->id}/status", ['status' => 'suspended', 'reason' => 'abuse'])
            ->assertOk()->assertJsonPath('by_billing', false);
        $this->postJson("/api/admin/businesses/{$this->business->id}/subscriptions", ['plan' => 'pro', 'status' => 'active'])
            ->assertCreated();
        $this->enforce();
        $this->assertSame(BusinessStatus::SUSPENDED, $this->statusOf());
        $this->assertSame('abuse', $this->business->fresh()->status_reason);

        // A closed business is not suspended over billing either
        $closedOwner = User::create(['name' => 'C', 'email' => 'c@test.dev', 'password' => bcrypt('secret-123')]);
        $closed = $this->makeBusiness('closed', $closedOwner);
        $closed->forceFill(['status' => BusinessStatus::CLOSED])->save();
        $this->subscribe(['status' => 'trialing', 'trial_ends_at' => now()->subDays(30)], $closed);
        $this->enforce();
        $this->assertSame(BusinessStatus::CLOSED, $this->statusOf($closed));
    }
}
