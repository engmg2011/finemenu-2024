<?php

namespace App\Billing;

use App\Constants\BusinessStatus;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\User;
use App\Notifications\BillingReminder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Emails the business owner as its subscription runs out, at most once per stage:
 *  - ending: config('saas.reminder_days') days before a trial / cancelled or manual period ends;
 *  - lapsed: coverage ended, the grace period started;
 *  - final: one day before the suspension;
 *  - suspended: billing suspended the business.
 * Only the latest stage reached is sent (a business found late doesn't get all of them at once).
 * Owners without an email address (phone sign-ups) get nothing.
 */
class BillingReminders
{
    public const ENDING = 'ending';
    public const LAPSED = 'lapsed';
    public const FINAL = 'final';
    public const SUSPENDED = 'suspended';

    public const REASON_TRIAL = 'trial';
    public const REASON_PAYMENT = 'payment_failed';
    public const REASON_ENDED = 'ended';

    public function __construct(private BillingLifecycle $lifecycle)
    {
    }

    /** Sends the reminder due for this business, if any; returns its stage. */
    public function send(Business $business): ?string
    {
        $subscription = $this->lifecycle->currentSubscription($business->id);
        $coverage = $this->lifecycle->coverage($subscription);
        [$stage, $about] = $this->stage($business, $coverage) ?? [null, null];
        if (!$stage) {
            return null;
        }
        $owner = User::find($business->user_id);
        $email = trim((string) $owner?->email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $key = $stage . ':' . ($subscription?->id ?? 0) . ':' . $about->timestamp;
        if (DB::table('billing_reminders')->where('business_id', $business->id)->where('key', $key)->exists()) {
            return null;
        }

        $owner->notify(new BillingReminder($business, $stage, $this->reason($subscription),
            $coverage['lapses_at'], $coverage['suspends_at']));
        try {
            DB::table('billing_reminders')->insert(['business_id' => $business->id, 'stage' => $stage,
                'key' => $key, 'email' => $email, 'sent_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // a concurrent run sent it too
        }
        Log::info('Billing reminder sent', ['business' => $business->id, 'stage' => $stage]);
        return $stage;
    }

    /** [stage, the date it is about] or null when nothing is due. */
    private function stage(Business $business, array $coverage): ?array
    {
        if ($business->status === BusinessStatus::SUSPENDED) {
            return $business->billing_suspended_at ? [self::SUSPENDED, $business->billing_suspended_at] : null;
        }
        if (!in_array($business->status ?? BusinessStatus::ACTIVE, BusinessStatus::OPERATING, true)) {
            return null;
        }
        return match ($coverage['state']) {
            BillingLifecycle::GRACE => $coverage['suspends_at']->lte(now()->addDay())
                ? [self::FINAL, $coverage['lapses_at']] : [self::LAPSED, $coverage['lapses_at']],
            BillingLifecycle::COVERED => $coverage['lapses_at']
                && $coverage['lapses_at']->lte(now()->addDays(max(0, (int) config('saas.reminder_days', 3))))
                ? [self::ENDING, $coverage['lapses_at']] : null,
            default => null,
        };
    }

    private function reason(?BusinessSubscription $subscription): string
    {
        return match ($subscription?->status) {
            BusinessSubscription::TRIALING => self::REASON_TRIAL,
            BusinessSubscription::PAST_DUE => self::REASON_PAYMENT,
            default => self::REASON_ENDED,
        };
    }
}
