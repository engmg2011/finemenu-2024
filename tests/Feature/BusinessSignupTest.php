<?php

namespace Tests\Feature;

use App\Constants\BusinessStatus;
use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\InitRegister;
use App\Models\Menu;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Self-service business sign-up (POST api/auth/register with businessName + businessType):
 * validated, all or nothing, starts a trial, unique slugs.
 */
class BusinessSignupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        foreach ([RolesConstants::BUSINESS_OWNER, RolesConstants::ADMIN, RolesConstants::BRANCH_MANAGER,
                     RolesConstants::SUPERVISOR, RolesConstants::CASHIER, RolesConstants::KITCHEN, RolesConstants::DRIVER] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function register(string $phone, array $extra = [])
    {
        InitRegister::create(['phone' => $phone, 'code' => '1234']);
        return $this->postJson('/api/auth/register', $extra + [
            'name' => 'New Owner', 'phone' => $phone, 'code' => '1234',
            'password' => 'secret-123', 'password_confirmation' => 'secret-123',
            'businessName' => 'Sea View', 'businessType' => 'chalet',
        ]);
    }

    public function test_owner_signup_creates_a_business_on_trial(): void
    {
        $this->register('50001001')->assertOk()->assertJsonStructure(['token']);

        $user = User::where('phone', '50001001')->firstOrFail();
        $business = Business::findOrFail($user->business_id);
        $this->assertSame($user->id, $business->user_id);
        $this->assertSame('chalet', $business->type);
        $this->assertSame(BusinessStatus::TRIAL, $business->status);
        $subscription = $business->subscription;
        $this->assertSame(\App\Models\BusinessSubscription::TRIALING, $subscription->status);
        $this->assertNull($subscription->plan_id, 'no trial plan configured: no limits during the trial');
        $this->assertTrue($subscription->trial_ends_at->between(now()->addDays(13), now()->addDays(15)));
        $this->assertTrue($user->hasRole(RolesConstants::BUSINESS_OWNER));
        $this->assertSame(1, Menu::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(1, Branch::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame('sea-view', $business->slug);
    }

    public function test_same_business_name_gets_a_unique_slug(): void
    {
        $this->register('50001001')->assertOk();
        $this->register('50001002')->assertOk();
        $this->register('50001003')->assertOk();
        $slugs = Business::orderBy('id')->pluck('slug')->all();
        $this->assertSame(['sea-view', 'sea-view-2', 'sea-view-3'], $slugs);
        // The first menu and branch share their business's slug
        foreach (Business::all() as $business) {
            $this->assertSame($business->slug, Menu::withoutGlobalScopes()->where('business_id', $business->id)->value('slug'));
            $this->assertSame($business->slug, Branch::withoutGlobalScopes()->where('business_id', $business->id)->value('slug'));
        }
    }

    public function test_business_fields_are_validated(): void
    {
        $this->register('50001001', ['businessType' => null])->assertStatus(400)
            ->assertJsonValidationErrors('businessType', 'errors');
        $this->register('50001002', ['businessName' => null])->assertStatus(400)
            ->assertJsonValidationErrors('businessName', 'errors');
        $this->register('50001003', ['businessType' => 'casino'])->assertStatus(400)
            ->assertJsonValidationErrors('businessType', 'errors');
        $this->register('50001004', ['businessName' => '---'])->assertStatus(400)
            ->assertJsonValidationErrors('businessName', 'errors');
        $this->assertSame(0, User::count());
        $this->assertSame(0, Business::count());
    }

    public function test_plain_user_signup_still_works(): void
    {
        $this->register('50001001', ['businessName' => null, 'businessType' => null])->assertOk();
        $this->assertNull(User::where('phone', '50001001')->value('business_id'));
        $this->assertSame(0, Business::count());
    }

    public function test_failed_signup_leaves_nothing_behind(): void
    {
        Branch::creating(fn() => throw new \RuntimeException('branch insert failed'));
        $this->register('50001001')->assertStatus(500);
        $this->assertSame(0, User::count());
        $this->assertSame(0, Business::count());
        $this->assertSame(0, Menu::withoutGlobalScopes()->count());
    }
}
