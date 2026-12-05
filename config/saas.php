<?php

return [
    // Days a business signed up through `register` stays on trial (business_subscriptions.trial_ends_at)
    'trial_days' => (int) env('SAAS_TRIAL_DAYS', 14),

    // Plan a new sign-up trials (plans.slug); null = no plan, so no limits during the trial
    'trial_plan' => env('SAAS_TRIAL_PLAN'),
];
