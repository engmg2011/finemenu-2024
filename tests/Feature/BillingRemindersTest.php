<?php

namespace Tests\Feature;

use App\Billing\BillingReminders;
use App\Constants\BusinessStatus;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\User;
use App\Notifications\BillingReminder;
use App\Services\SmsService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The daily billing run emails the owner once per stage as the subscription runs out. */
class BillingRemindersTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['saas.grace_days' => 7, 'saas.reminder_days' => 3, 'saas.billing_return_url' => 'https://dash.test/billing']);
        Notification::fake();
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->business = Business::create(['name' => 'Sea View', 'user_id' => $this->owner->id, 'slug' => 'sea-view']);
        $this->business->forceFill(['status' => BusinessStatus::TRIAL])->save();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function runBilling(): void
    {
        $this->artisan('saas:enforce-billing')->assertSuccessful();
    }

    /** Stages emailed so far, in order. */
    private function sentStages(): array
    {
        return Notification::sent($this->owner, BillingReminder::class)->map(fn($n) => $n->stage)->values()->all();
    }

    public function test_trial_reminders_follow_the_stages_once_each(): void
    {
        $this->business->subscriptions()->create(['status' => 'trialing', 'trial_ends_at' => now()->addDays(5), 'provider' => 'manual']);

        $this->runBilling();
        $this->assertSame([], $this->sentStages(), 'too early to remind');

        $this->travel(3)->days();               // trial ends in 2 days
        $this->runBilling();
        $this->runBilling();                            // the same day again: nothing new
        $this->assertSame([BillingReminders::ENDING], $this->sentStages());

        $this->travel(3)->days();               // trial ended yesterday: grace
        $this->runBilling();
        $this->travel(5)->days();               // suspended tomorrow
        $this->runBilling();
        $this->travel(2)->days();               // suspended
        $this->runBilling();
        $this->runBilling();
        $this->assertSame([BillingReminders::ENDING, BillingReminders::LAPSED, BillingReminders::FINAL,
            BillingReminders::SUSPENDED], $this->sentStages());
        $this->assertSame(BusinessStatus::SUSPENDED, $this->business->fresh()->status);
        $this->assertSame(4, \DB::table('billing_reminders')->where('business_id', $this->business->id)->count());
    }

    public function test_a_business_found_late_gets_only_the_latest_stage(): void
    {
        $this->business->subscriptions()->create(['status' => 'trialing', 'trial_ends_at' => now()->subDays(7)->addHours(2), 'provider' => 'manual']);
        $this->runBilling();
        $this->assertSame([BillingReminders::FINAL], $this->sentStages());
    }

    public function test_failed_payment_email_and_a_new_failure_reminds_again(): void
    {
        $this->business->forceFill(['status' => BusinessStatus::ACTIVE])->save();
        $sub = $this->business->subscriptions()->create(['status' => 'past_due', 'past_due_at' => now()->subDay(),
            'provider' => 'paypal', 'provider_subscription_id' => 'I-1']);
        $this->runBilling();
        $this->assertSame([BillingReminders::LAPSED], $this->sentStages());
        $mail = Notification::sent($this->owner, BillingReminder::class)->first()->toMail($this->owner);
        $this->assertStringContainsString('Sea View will be suspended on', $mail->subject);
        $this->assertStringContainsString('did not go through', implode(' ', $mail->introLines));
        $this->assertSame('https://dash.test/billing', $mail->actionUrl);
        $this->assertSame('Update payment', $mail->actionText);

        // Paid, then a later payment fails: a new reminder
        $sub->forceFill(['status' => 'active', 'past_due_at' => null])->save();
        $this->travel(40)->days();
        $sub->forceFill(['status' => 'past_due', 'past_due_at' => now()])->save();
        $this->runBilling();
        $this->assertSame([BillingReminders::LAPSED, BillingReminders::LAPSED], $this->sentStages());
    }

    public function test_nothing_for_paying_admin_suspended_or_phone_only_owners(): void
    {
        $sub = $this->business->subscriptions()->create(['status' => 'active', 'provider' => 'paypal', 'provider_subscription_id' => 'I-1']);
        $this->runBilling();
        $this->assertSame([], $this->sentStages(), 'a paying business');

        $sub->forceFill(['status' => 'canceled', 'current_period_end' => now()->subDays(10)])->save();
        $this->business->forceFill(['status' => BusinessStatus::SUSPENDED])->save(); // by an admin
        $this->runBilling();
        $this->assertSame([], $this->sentStages(), 'an admin suspension is not billing\'s to announce');

        // No email and no phone: nothing to send, suspended all the same
        $this->owner->forceFill(['email' => '', 'phone' => null])->save();
        $this->business->forceFill(['status' => BusinessStatus::ACTIVE])->save();
        $this->runBilling();
        $this->assertSame(BusinessStatus::SUSPENDED, $this->business->fresh()->status);
        Notification::assertNothingSent();
    }

    private function fakeSms(bool $configured = true, bool $fails = false): \ArrayObject
    {
        $sent = new \ArrayObject();
        $this->app->instance(SmsService::class, new class($sent, $configured, $fails) extends SmsService {
            public function __construct(private \ArrayObject $sent, private bool $isConfigured, private bool $fails)
            {
            }

            public function configured(): bool
            {
                return $this->isConfigured;
            }

            public function sendSMS(string $mobile, string $message)
            {
                if ($this->fails) {
                    throw new \RuntimeException('SMS not sent: ERR');
                }
                $this->sent[] = [$mobile, $message];
                return ['success' => true];
            }
        });
        return $sent;
    }

    public function test_phone_only_owners_get_an_sms_once(): void
    {
        $this->owner->forceFill(['email' => '', 'phone' => '96550001001'])->save();
        $this->business->subscriptions()->create(['status' => 'trialing', 'trial_ends_at' => now()->subDay(), 'provider' => 'manual']);
        $sent = $this->fakeSms();

        $this->runBilling();
        $this->runBilling();
        Notification::assertNothingSent();
        $this->assertCount(1, $sent);
        [$phone, $text] = $sent[0];
        $this->assertSame('96550001001', $phone);
        $this->assertSame('The free trial for Sea View has ended. It will be suspended on '
            . now()->addDays(6)->toFormattedDateString() . ' unless paid. https://dash.test/billing', $text);
        $this->assertDatabaseHas('billing_reminders', ['business_id' => $this->business->id, 'stage' => 'lapsed',
            'channel' => 'sms', 'phone' => '96550001001']);
    }

    public function test_sms_is_retried_when_it_fails_and_skipped_when_not_configured(): void
    {
        $this->owner->forceFill(['email' => '', 'phone' => '96550001001'])->save();
        $this->business->subscriptions()->create(['status' => 'trialing', 'trial_ends_at' => now()->subDay(), 'provider' => 'manual']);

        $this->fakeSms(configured: false);
        $this->runBilling();
        $this->fakeSms(fails: true);
        $this->runBilling();
        $this->assertDatabaseCount('billing_reminders', 0);

        $sent = $this->fakeSms();
        $this->runBilling();
        $this->assertCount(1, $sent);
    }

    public function test_phone_signups_placeholder_email_gets_an_sms_not_an_email(): void
    {
        config(['app.domain' => 'finemenu.test']);
        $this->owner->forceFill(['email' => '96550001001@finemenu.test', 'phone' => '96550001001'])->save();
        $this->business->subscriptions()->create(['status' => 'trialing', 'trial_ends_at' => now()->subDay(), 'provider' => 'manual']);
        $sent = $this->fakeSms();
        $this->runBilling();
        Notification::assertNothingSent();
        $this->assertCount(1, $sent);
    }

    public function test_owners_with_an_email_are_not_texted(): void
    {
        $this->owner->forceFill(['phone' => '96550001001'])->save();
        $this->business->subscriptions()->create(['status' => 'trialing', 'trial_ends_at' => now()->subDay(), 'provider' => 'manual']);
        $sent = $this->fakeSms();
        $this->runBilling();
        $this->assertCount(0, $sent);
        $this->assertSame([BillingReminders::LAPSED], $this->sentStages());
    }

    public function test_every_stage_renders(): void
    {
        foreach ([BillingReminders::ENDING, BillingReminders::LAPSED, BillingReminders::FINAL, BillingReminders::SUSPENDED] as $stage) {
            foreach ([BillingReminders::REASON_TRIAL, BillingReminders::REASON_PAYMENT, BillingReminders::REASON_ENDED] as $reason) {
                $html = (string) (new BillingReminder($this->business, $stage, $reason, now(), now()->addWeek()))
                    ->toMail($this->owner)->render();
                $this->assertStringContainsString('Sea View', $html);
                $sms = (new BillingReminder($this->business, $stage, $reason, now(), now()->addWeek()))->toSms();
                $this->assertStringContainsString('Sea View', $sms);
                $this->assertLessThanOrEqual(160, mb_strlen($sms), $sms);
            }
        }
    }
}
