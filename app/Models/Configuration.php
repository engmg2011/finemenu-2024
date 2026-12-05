<?php

namespace App\Models;

use App\Support\BusinessConfigKeys;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Configuration extends Model
{
    use HasFactory;
    use \App\Tenancy\BelongsToTenantThroughParent;
    protected static string $tenantParent = 'configurable';
    protected static array $tenantParentTypes = [Business::class];

    protected $guarded = ['id'];

    // Never serialized as is: use presentFor(), which masks secrets
    protected $hidden = ['created_at', 'updated_at', 'value'];

    /**
     * Secret keys (BusinessConfigKeys) are encrypted in the database. In memory the value is
     * always plain: decrypted when read, encrypted only for the write itself.
     */
    protected static function booted(): void
    {
        static::retrieved(function (self $config) {
            $config->decryptSecret();
            $config->syncOriginalAttribute('value');
        });
        static::saving(function (self $config) {
            if ($config->value !== null && BusinessConfigKeys::isSecret((string) $config->key)) {
                $config->plainSecret = $config->value;
                $config->attributes['value'] = Crypt::encryptString((string) $config->value);
            }
        });
        static::saved(function (self $config) {
            if ($config->plainSecret !== null) {
                $config->attributes['value'] = $config->plainSecret;
                $config->plainSecret = null;
                $config->syncOriginalAttribute('value');
            }
        });
    }

    private ?string $plainSecret = null;

    private function decryptSecret(): void
    {
        $value = $this->attributes['value'] ?? null;
        if ($value === null || !BusinessConfigKeys::isSecret((string) ($this->attributes['key'] ?? ''))) {
            return;
        }
        try {
            $this->attributes['value'] = Crypt::decryptString($value);
        } catch (DecryptException) {
            // stored before encryption was added: left as is until the migration or next save
        }
    }

    /** What may be shown: public keys in full, staff-only keys in full to staff, secrets masked to staff. */
    public function presentFor(bool $staff): ?array
    {
        if (!$staff && !BusinessConfigKeys::isPublic($this->key)) {
            return null;
        }
        $value = BusinessConfigKeys::isSecret($this->key) ? BusinessConfigKeys::mask($this->value) : $this->value;
        return ['id' => $this->id, 'key' => $this->key, 'value' => $value];
    }

    public function configurable()
    {
        return $this->morphTo();
    }
}
