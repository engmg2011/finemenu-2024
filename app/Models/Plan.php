<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A platform plan a business can subscribe to. Limits and features are data, so plans can
 * be changed without code: a missing or null limit means unlimited, null features means all.
 */
class Plan extends Model
{
    public const LEGACY = 'legacy';

    /** Limit keys a plan may set. */
    public const LIMITS = ['branches', 'staff', 'items'];

    protected $guarded = ['id'];

    protected $casts = [
        'price' => 'decimal:3',
        'limits' => 'array',
        'features' => 'array',
        'provider_ids' => 'array',
        'is_public' => 'boolean',
        'is_active' => 'boolean',
    ];

    // Gateway ids are internal
    protected $hidden = ['provider_ids', 'created_at', 'updated_at'];

    public function limit(string $key): ?int
    {
        $value = $this->limits[$key] ?? null;
        return $value === null ? null : (int) $value;
    }

    public function hasFeature(string $feature): bool
    {
        return $this->features === null || in_array($feature, $this->features, true);
    }

    public function providerId(string $provider): ?string
    {
        return $this->provider_ids[$provider] ?? null;
    }
}
