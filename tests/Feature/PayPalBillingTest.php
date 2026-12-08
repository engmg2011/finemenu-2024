<?php

namespace Tests\Feature;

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
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Paying for a plan with PayPal Subscriptions; PayPal's API is faked. */
class PayPalBillingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private User $cashier;
    private Plan $pro;

    /** What the fake PayPal API answers. */
    private string $remoteStatus = 'APPROVAL_PENDING';
    private ?string $nextBilling = null;
    private string $verification = 'SUCCESS';
    private bool $paypalDown = false;
    private int $created = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        config(['services.paypal' => ['mode' => 'sandbox', 'client_id' => 'cid', 'client_secret' => 'secret',
            'webhook_id' => 'WH-1', 'brand_name' => 'Test'], 'saas.billing_return_url' => 'https://dash.test/billing']);
        foreach ([RolesConstants::BUSINESS_OWNER, RolesConstants::CASHIER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $this->business = Business::create(['name' => 'Biz', 'user_id' => $this->owner->id, 'slug' => 'biz']);
        $this->business->forceFill(['status' => BusinessStatus::TRIAL])->save();
        $this->owner->update(['business_id' => $this->business->id]);
        $menu = Menu::create(['slug' => 'menu', 'business_id' => $this->business->id, 'user_id' => $this->owner->id]);
        Branch::create(['business_id' => $this->business->id, 'menu_id' => $menu->id, 'slug' => 'branch']);
        $this->business->subscriptions()->create(['status' => 'trialing', 'trial_ends_at' => now()->addDays(5), 'provider' => 'manual']);
        $this->cashier = User::create(['name' => 'Cashier', 'email' => 'c@test.dev', 'password' => bcrypt('secret-123'),
            'business_id' => $this->business->id, 'is_employee' => true]);
        $this->cashier->assignRole(RolesConstants::CASHIER);
        $this->pro = Plan::create(['slug' => 'pro', 'name' => 'Pro', 'price' => 19, 'provider_ids' => ['paypal' => 'P-PRO']]);

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if ($this->paypalDown) {
                return Http::response(['name' => 'INTERNAL_SERVER_ERROR'], 500);
            }
            if (str_ends_with($url, '/v1/oauth2/token')) {
                return Http::response(['access_token' => 'TOKEN', 'expires_in' => 32400]);
            }
            if (str_ends_with($url, '/v1/notifications/verify-webhook-signature')) {
                return Http::response(['verification_status' => $this->verification]);
            }
            if (str_ends_with($url, '/cancel')) {
                return Http::response(null, 204);
            }
            if ($request->method() === 'POST' && str_ends_with($url, '/v1/billing/subscriptions')) {
                $this->created++;
                return Http::response(['id' => "I-SUB{$this->created}", 'status' => 'APPROVAL_PENDING', 'links' => [
                    ['rel' => 'approve', 'href' => "https://www.sandbox.paypal.com/approve/I-SUB{$this->created}"]]], 201);
            }
            if ($request->method() === 'GET' && str_contains($url, '/v1/billing/subscriptions/')) {
                return Http::response(['id' => basename($url), 'status' => $this->remoteStatus,
                    'billing_info' => ['next_billing_time' => $this->nextBilling]]);
            }
            return Http::response(['name' => 'NOT_FOUND'], 404);
        });
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function checkout(): string
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        return $this->postJson("/api/business/{$this->business->id}/subscription/checkout", ['plan' => 'pro'])
            ->assertOk()->json('approve_url');
    }

    private function webhook(string $type, array $resource, array $headers = null)
    {
        $headers ??= ['PAYPAL-AUTH-ALGO' => 'SHA256withRSA', 'PAYPAL-CERT-URL' => 'https://api.paypal.com/cert',
            'PAYPAL-TRANSMISSION-ID' => 't1', 'PAYPAL-TRANSMISSION-SIG' => 'sig', 'PAYPAL-TRANSMISSION-TIME' => now()->toIso8601String()];
        return $this->call('POST', '/api/billing/paypal/webhook', [], [], [],
            collect($headers)->mapWithKeys(fn($v, $k) => ['HTTP_' . str_replace('-', '_', $k) => $v])->all()
            + ['CONTENT_TYPE' => 'application/json'],
            json_encode(['id' => 'WH-EVT', 'event_type' => $type, 'resource' => $resource]));
    }

    private function current(): BusinessSubscription
    {
        return $this->business->fresh()->subscription;
    }

    public function test_checkout_returns_paypal_approval_and_keeps_the_current_plan_until_paid(): void
    {
        $this->assertSame('https://www.sandbox.paypal.com/approve/I-SUB1', $this->checkout());

        $pending = BusinessSubscription::where('provider_subscription_id', 'I-SUB1')->firstOrFail();
        $this->assertSame(BusinessSubscription::INCOMPLETE, $pending->status);
        $this->assertSame(BusinessSubscription::TRIALING, $this->current()->status, 'unpaid checkout is not current');
        Http::assertSent(fn(HttpRequest $r) => str_ends_with($r->url(), '/v1/billing/subscriptions')
            && $r['plan_id'] === 'P-PRO' && $r['custom_id'] === (string) $pending->id
            && $r['application_context']['return_url'] === route('billing.return', ['provider' => 'paypal']));
    }

    public function test_checkout_is_validated_and_authorized(): void
    {
        Sanctum::actingAs($this->cashier, [], 'sanctum');
        $url = "/api/business/{$this->business->id}/subscription/checkout";
        $this->postJson($url, ['plan' => 'pro'])->assertForbidden();

        Sanctum::actingAs($this->owner, [], 'sanctum');
        Plan::create(['slug' => 'free', 'name' => 'Free', 'price' => 0, 'provider_ids' => ['paypal' => 'P-F']]);
        Plan::create(['slug' => 'nopaypal', 'name' => 'X', 'price' => 5]);
        $this->postJson($url, ['plan' => 'nope'])->assertStatus(422);
        $this->postJson($url, ['plan' => 'free'])->assertStatus(422);
        $this->postJson($url, ['plan' => 'nopaypal'])->assertStatus(422);
        $this->postJson($url, ['plan' => 'pro', 'provider' => 'bitcoin'])->assertStatus(422);

        config(['services.paypal.client_id' => null]);
        $this->postJson($url, ['plan' => 'pro'])->assertStatus(422);
        config(['services.paypal.client_id' => 'cid']);

        $this->paypalDown = true;
        $this->postJson($url, ['plan' => 'pro'])->assertStatus(502);
        $this->assertSame(0, BusinessSubscription::where('provider', 'paypal')->count(), 'failed checkout leaves nothing');
    }

    public function test_return_after_approval_activates_from_paypal_state_not_the_url(): void
    {
        $this->checkout();
        // Still pending at PayPal: the redirect alone can't activate anything
        $this->get('/api/billing/paypal/return?subscription_id=I-SUB1&status=ACTIVE')
            ->assertRedirect('https://dash.test/billing?billing=pending');
        $this->assertSame(BusinessSubscription::TRIALING, $this->current()->status);

        $this->remoteStatus = 'ACTIVE';
        $this->nextBilling = now()->addMonth()->startOfSecond()->toIso8601String();
        $this->get('/api/billing/paypal/return?subscription_id=I-SUB1')->assertRedirect('https://dash.test/billing?billing=success');
        $current = $this->current();
        $this->assertSame(BusinessSubscription::ACTIVE, $current->status);
        $this->assertSame('pro', $current->plan->slug);
        $this->assertTrue($current->current_period_end->equalTo(now()->addMonth()->startOfSecond()));
        $this->assertSame(BusinessStatus::ACTIVE, $this->business->fresh()->status, 'trial ends once paid');

        $this->get('/api/billing/paypal/return?subscription_id=I-NOPE')->assertRedirect('https://dash.test/billing?billing=unknown');
    }

    public function test_a_business_suspended_for_not_paying_can_pay_and_is_reactivated(): void
    {
        $this->travel(13)->days(); // trial ended 8 days ago, past the 7 grace days
        $this->artisan('saas:enforce-billing')->assertSuccessful();
        $this->assertSame(BusinessStatus::SUSPENDED, $this->business->fresh()->status);

        $this->checkout(); // paying is allowed while suspended
        $this->remoteStatus = 'ACTIVE';
        $this->get('/api/billing/paypal/return?subscription_id=I-SUB1')->assertRedirect('https://dash.test/billing?billing=success');
        $business = $this->business->fresh();
        $this->assertSame(BusinessStatus::ACTIVE, $business->status);
        $this->assertNull($business->billing_suspended_at);
    }

    public function test_failed_payment_starts_the_grace_period_once(): void
    {
        $this->checkout();
        $this->remoteStatus = 'ACTIVE';
        $this->webhook('BILLING.SUBSCRIPTION.ACTIVATED', ['id' => 'I-SUB1'])->assertOk();
        $this->remoteStatus = 'SUSPENDED';
        $this->webhook('BILLING.SUBSCRIPTION.PAYMENT.FAILED', ['id' => 'I-SUB1'])->assertOk();
        $since = $this->current()->past_due_at;
        $this->assertNotNull($since);
        $this->travel(2)->days();
        $this->webhook('BILLING.SUBSCRIPTION.SUSPENDED', ['id' => 'I-SUB1'])->assertOk();
        $this->assertTrue($this->current()->past_due_at->equalTo($since), 'a repeated failure does not restart the grace');

        $this->remoteStatus = 'ACTIVE';
        $this->webhook('BILLING.SUBSCRIPTION.RE-ACTIVATED', ['id' => 'I-SUB1'])->assertOk();
        $this->assertNull($this->current()->past_due_at);
    }

    public function test_changing_plan_cancels_the_previous_paypal_subscription(): void
    {
        $this->checkout();
        $this->remoteStatus = 'ACTIVE';
        $this->get('/api/billing/paypal/return?subscription_id=I-SUB1');
        $this->checkout();
        $this->get('/api/billing/paypal/return?subscription_id=I-SUB2');

        $this->assertSame('I-SUB2', $this->current()->provider_subscription_id);
        $this->assertSame(BusinessSubscription::CANCELED,
            BusinessSubscription::where('provider_subscription_id', 'I-SUB1')->value('status'));
        Http::assertSent(fn(HttpRequest $r) => str_ends_with($r->url(), '/v1/billing/subscriptions/I-SUB1/cancel'));
    }

    public function test_webhooks_are_verified_then_synced_from_paypal(): void
    {
        $this->checkout();

        $this->verification = 'FAILURE';
        $this->remoteStatus = 'ACTIVE';
        $this->webhook('BILLING.SUBSCRIPTION.ACTIVATED', ['id' => 'I-SUB1'])->assertStatus(400);
        $this->webhook('BILLING.SUBSCRIPTION.ACTIVATED', ['id' => 'I-SUB1'], [])->assertStatus(400);
        $this->assertSame(BusinessSubscription::TRIALING, $this->current()->status);

        $this->verification = 'SUCCESS';
        $this->webhook('BILLING.SUBSCRIPTION.ACTIVATED', ['id' => 'I-SUB1'])->assertOk();
        $this->assertSame(BusinessSubscription::ACTIVE, $this->current()->status);
        Http::assertSent(fn(HttpRequest $r) => str_ends_with($r->url(), '/verify-webhook-signature')
            && $r['webhook_id'] === 'WH-1' && $r['webhook_event']['event_type'] === 'BILLING.SUBSCRIPTION.ACTIVATED');

        // Renewal payment: the period moves on
        $this->nextBilling = now()->addMonths(2)->startOfSecond()->toIso8601String();
        $this->webhook('PAYMENT.SALE.COMPLETED', ['id' => 'SALE-1', 'billing_agreement_id' => 'I-SUB1'])->assertOk();
        $this->assertTrue($this->current()->current_period_end->equalTo(now()->addMonths(2)->startOfSecond()));

        // Payment failed: PayPal suspends, we mark past due
        $this->remoteStatus = 'SUSPENDED';
        $this->webhook('BILLING.SUBSCRIPTION.SUSPENDED', ['id' => 'I-SUB1'])->assertOk();
        $this->assertSame(BusinessSubscription::PAST_DUE, $this->current()->status);

        // Events we don't handle, or for unknown subscriptions, are acknowledged and ignored
        $this->webhook('CHECKOUT.ORDER.APPROVED', ['id' => 'X'])->assertOk();
        $this->webhook('BILLING.SUBSCRIPTION.CANCELLED', ['id' => 'I-OTHER'])->assertOk();
        $this->assertSame(BusinessSubscription::PAST_DUE, $this->current()->status);
    }

    public function test_owner_cancels_and_keeps_the_plan_until_the_period_ends(): void
    {
        $this->checkout();
        $this->remoteStatus = 'ACTIVE';
        $this->nextBilling = now()->addDays(20)->startOfSecond()->toIso8601String();
        $this->get('/api/billing/paypal/return?subscription_id=I-SUB1');

        Sanctum::actingAs($this->cashier, [], 'sanctum');
        $this->postJson("/api/business/{$this->business->id}/subscription/cancel")->assertForbidden();
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->postJson("/api/business/{$this->business->id}/subscription/cancel", ['reason' => 'Too expensive'])
            ->assertOk()->assertJsonPath('status', 'canceled');
        Http::assertSent(fn(HttpRequest $r) => str_ends_with($r->url(), '/I-SUB1/cancel') && $r['reason'] === 'Too expensive');

        $current = $this->current();
        $this->assertSame(BusinessSubscription::CANCELED, $current->status);
        $this->assertSame('pro', $current->plan->slug, 'plan kept');
        $this->assertTrue($current->endsAt()->isFuture(), 'paid until the period ends');
        $this->postJson("/api/business/{$this->business->id}/subscription/cancel")->assertStatus(422);
    }

    public function test_another_business_cannot_start_or_cancel_billing_here(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'o@test.dev', 'password' => bcrypt('secret-123')]);
        $other->assignRole(RolesConstants::BUSINESS_OWNER);
        $otherBiz = Business::create(['name' => 'B', 'user_id' => $other->id, 'slug' => 'b']);
        $other->update(['business_id' => $otherBiz->id]);
        Sanctum::actingAs($other, [], 'sanctum');
        $this->postJson("/api/business/{$this->business->id}/subscription/checkout", ['plan' => 'pro'])->assertForbidden();
        $this->postJson("/api/business/{$this->business->id}/subscription/cancel")->assertForbidden();
    }
}
