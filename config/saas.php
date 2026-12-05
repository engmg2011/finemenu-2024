<?php

return [
    // Days a business signed up through `register` stays on trial (business.trial_ends_at)
    'trial_days' => (int) env('SAAS_TRIAL_DAYS', 14),
];
