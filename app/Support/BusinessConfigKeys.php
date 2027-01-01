<?php

namespace App\Support;

use App\Constants\ConfigurationConstants as C;

/**
 * The configuration keys a business may set, how each is validated, and who may read it.
 *
 *  - public: returned to anyone (apps read these before login: OneSignal app ids, timezone, ...)
 *  - secret: encrypted in the database and never returned in full, only masked to staff
 *  - neither: returned to the business's staff only
 */
final class BusinessConfigKeys
{
    public const KEYS = [
        C::TIMEZONE => ['rules' => ['timezone:all'], 'public' => true],
        C::RESERVATIONS_MARGIN => ['rules' => ['integer', 'min:0', 'max:604800'], 'public' => true], // seconds
        C::ALLOW_RESERVATION_MARGIN => ['rules' => ['boolean'], 'public' => true],
        C::CHECK_IN_AT => ['rules' => ['date_format:H:i,H:i:s'], 'public' => true],
        C::CHECK_OUT_AT => ['rules' => ['date_format:H:i,H:i:s'], 'public' => true],
        C::IS_24_MODE => ['rules' => ['boolean'], 'public' => true],
        C::HOTEL_WEEKEND_NIGHTS => ['rules' => ['string', 'regex:/^[0-6](\s*,\s*[0-6])*$/'], 'public' => true],
        C::QR_ONESIGNAL_APP_ID => ['rules' => ['string', 'max:64'], 'public' => true],
        C::ORDERS_ONESIGNAL_APP_ID => ['rules' => ['string', 'max:64'], 'public' => true],
        C::QR_ONESIGNAL_REST_API_KEY => ['rules' => ['string', 'max:255'], 'secret' => true],
        C::QR_ONESIGNAL_USER_AUTH_KEY => ['rules' => ['string', 'max:255'], 'secret' => true],
        C::ORDERS_ONESIGNAL_REST_API_KEY => ['rules' => ['string', 'max:255'], 'secret' => true],
        C::ORDERS_ONESIGNAL_USER_AUTH_KEY => ['rules' => ['string', 'max:255'], 'secret' => true],
    ];

    /** Shown in place of a secret; sending it back unchanged keeps the stored value. */
    public const MASK_PREFIX = '********';

    public static function known(string $key): bool
    {
        return isset(self::KEYS[$key]);
    }

    public static function isPublic(string $key): bool
    {
        return self::KEYS[$key]['public'] ?? false;
    }

    public static function isSecret(string $key): bool
    {
        return self::KEYS[$key]['secret'] ?? false;
    }

    public static function rules(string $key): array
    {
        return self::KEYS[$key]['rules'] ?? [];
    }

    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') return $value;
        return self::MASK_PREFIX . (strlen($value) > 8 ? substr($value, -4) : '');
    }

    public static function isMasked($value): bool
    {
        return is_string($value) && str_starts_with($value, self::MASK_PREFIX);
    }
}
