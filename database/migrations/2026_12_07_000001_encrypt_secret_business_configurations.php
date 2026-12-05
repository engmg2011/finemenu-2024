<?php

use App\Support\BusinessConfigKeys;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Encrypt the secret configuration values (OneSignal REST / user-auth keys) stored in plain text.
 * Uses APP_KEY: rotating it without re-encrypting makes these values unreadable.
 */
return new class extends Migration
{
    private function secretRows()
    {
        $secretKeys = array_keys(array_filter(BusinessConfigKeys::KEYS, fn($k) => $k['secret'] ?? false));
        return DB::table('configurations')->whereIn('key', $secretKeys)->whereNotNull('value')->get(['id', 'value']);
    }

    private static function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);
            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    public function up(): void
    {
        foreach ($this->secretRows() as $row) {
            if (!self::isEncrypted($row->value)) {
                DB::table('configurations')->where('id', $row->id)->update(['value' => Crypt::encryptString($row->value)]);
            }
        }
    }

    public function down(): void
    {
        foreach ($this->secretRows() as $row) {
            if (self::isEncrypted($row->value)) {
                DB::table('configurations')->where('id', $row->id)->update(['value' => Crypt::decryptString($row->value)]);
            }
        }
    }
};
