<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business's plan over a period. The latest row per business is its current subscription
 * (Business::subscription()). Gateway-neutral: provider + provider_subscription_id link it to
 * PayPal, Hesabe, ... or `manual` (set by a platform admin).
 */
class BusinessSubscription extends Model
{
    use \App\Tenancy\BelongsToTenant;

    public const TRIALING = 'trialing';
    public const ACTIVE = 'active';
    public const PAST_DUE = 'past_due';
    public const CANCELED = 'canceled';
    /** Statuses an admin may set by hand. */
    public const STATUSES = [self::TRIALING, self::ACTIVE, self::PAST_DUE, self::CANCELED];
    /** A gateway checkout the owner hasn't approved yet: never the current subscription. */
    public const INCOMPLETE = 'incomplete';

    public const PROVIDER_MANUAL = 'manual';

    protected $guarded = ['id'];

    protected $casts = [
        'trial_ends_at' => 'datetime',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'canceled_at' => 'datetime',
        'past_due_at' => 'datetime',
    ];

    protected $hidden = ['provider_subscription_id'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** When the business stops being covered: trial end while trialing, else the period end (null = never). */
    public function endsAt(): ?\Illuminate\Support\Carbon
    {
        return $this->status === self::TRIALING ? $this->trial_ends_at : $this->current_period_end;
    }
}
