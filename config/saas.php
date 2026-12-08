<?php

return [
    // Days a business signed up through `register` stays on trial (business_subscriptions.trial_ends_at)
    'trial_days' => (int) env('SAAS_TRIAL_DAYS', 14),

    // Plan a new sign-up trials (plans.slug); null = no plan, so no limits during the trial
    'trial_plan' => env('SAAS_TRIAL_PLAN'),

    // Days a business keeps working after its trial ends, a payment fails or a cancelled period runs
    // out; then saas:enforce-billing (daily) suspends it until it pays
    'grace_days' => (int) env('SAAS_GRACE_DAYS', 7),

    // Days before a trial (or a cancelled / manual period) ends that the owner is emailed a reminder
    'reminder_days' => (int) env('SAAS_REMINDER_DAYS', 3),

    // Where the owner lands after approving or cancelling a payment (the dashboard's billing page).
    // Gets ?billing=success|canceled appended.
    'billing_return_url' => env('SAAS_BILLING_RETURN_URL', env('APP_URL')),
];
