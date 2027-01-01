<?php

namespace Tests\Feature;

use App\Constants\ConfigurationConstants as C;
use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Configuration;
use App\Models\Menu;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Business configuration: secrets (OneSignal REST / user-auth keys) are encrypted, never public,
 * and only known, valid keys can be set by staff with the settings permission.
 */
class BusinessConfigTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'rest-key-0123456789-SECRET';

    private Business $business;
    private User $owner;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach ([RolesConstants::BUSINESS_OWNER, RolesConstants::CASHIER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $this->business = Business::create(['name' => 'Biz', 'user_id' => $this->owner->id, 'slug' => 'biz']);
        $this->owner->update(['business_id' => $this->business->id]);
        $menu = Menu::create(['slug' => 'menu', 'business_id' => $this->business->id, 'user_id' => $this->owner->id]);
        Branch::create(['business_id' => $this->business->id, 'menu_id' => $menu->id, 'slug' => 'branch']);
        $this->cashier = User::create(['name' => 'Cashier', 'email' => 'cashier@test.dev', 'password' => bcrypt('secret-123'),
            'business_id' => $this->business->id, 'is_employee' => true]);
        $this->cashier->assignRole(RolesConstants::CASHIER);

        $this->business->setConfig(C::TIMEZONE, 'Asia/Kuwait');
        $this->business->setConfig(C::QR_ONESIGNAL_APP_ID, 'app-id-123');
        $this->business->setConfig(C::QR_ONESIGNAL_REST_API_KEY, self::SECRET);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function url(): string
    {
        return "/api/business/{$this->business->id}/config";
    }

    public function test_secrets_are_encrypted_at_rest_and_plain_in_code(): void
    {
        $stored = DB::table('configurations')->where('key', C::QR_ONESIGNAL_REST_API_KEY)->value('value');
        $this->assertNotSame(self::SECRET, $stored);
        $this->assertSame(self::SECRET, Crypt::decryptString($stored));
        $this->assertSame(self::SECRET, $this->business->fresh()->getConfig(C::QR_ONESIGNAL_REST_API_KEY));
        $this->assertSame('Asia/Kuwait', DB::table('configurations')->where('key', C::TIMEZONE)->value('value'));
    }

    public function test_public_config_has_no_secrets(): void
    {
        $response = $this->getJson($this->url())->assertOk();
        $this->assertEqualsCanonicalizing([C::TIMEZONE, C::QR_ONESIGNAL_APP_ID], collect($response->json())->pluck('key')->all());
        $this->assertStringNotContainsString('SECRET', $response->getContent());

        // A cashier without the settings permission sees the same
        Sanctum::actingAs($this->cashier, [], 'sanctum');
        $this->assertStringNotContainsString(C::QR_ONESIGNAL_REST_API_KEY, $this->getJson($this->url())->getContent());
    }

    public function test_owner_sees_secrets_masked(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $response = $this->getJson($this->url())->assertOk();
        $secret = collect($response->json())->firstWhere('key', C::QR_ONESIGNAL_REST_API_KEY);
        $this->assertSame('********CRET', $secret['value']);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_business_json_never_includes_configurations(): void
    {
        $business = $this->business->fresh();
        $business->getConfig(C::TIMEZONE); // loads the relation
        $this->assertArrayNotHasKey('configurations', $business->toArray());
        $this->assertStringNotContainsString('SECRET', json_encode(Configuration::all()));
    }

    public function test_owner_sets_known_valid_keys(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->postJson($this->url(), ['configurations' => [
            ['key' => C::TIMEZONE, 'value' => 'Europe/London'],
            ['key' => C::QR_ONESIGNAL_REST_API_KEY, 'value' => '********CRET'], // masked: unchanged
            ['key' => C::QR_ONESIGNAL_APP_ID, 'value' => null], // removed
            ['key' => C::ORDERS_ONESIGNAL_USER_AUTH_KEY, 'value' => 'new-auth-key'],
        ]])->assertOk();

        $business = $this->business->fresh();
        $this->assertSame('Europe/London', $business->getConfig(C::TIMEZONE));
        $this->assertSame(self::SECRET, $business->getConfig(C::QR_ONESIGNAL_REST_API_KEY));
        $this->assertNull($business->getConfig(C::QR_ONESIGNAL_APP_ID));
        $this->assertSame('new-auth-key', $business->getConfig(C::ORDERS_ONESIGNAL_USER_AUTH_KEY));
        $this->assertNotSame('new-auth-key',
            DB::table('configurations')->where('key', C::ORDERS_ONESIGNAL_USER_AUTH_KEY)->value('value'));
    }

    public function test_unknown_or_invalid_keys_are_rejected_and_nothing_is_saved(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->postJson($this->url(), ['configurations' => [
            ['key' => C::TIMEZONE, 'value' => 'Europe/London'],
            ['key' => 'APP_KEY', 'value' => 'x'],
        ]])->assertStatus(422)->assertJsonValidationErrors('configurations.1.key');
        $this->postJson($this->url(), ['configurations' => [
            ['key' => C::TIMEZONE, 'value' => 'Mars/Olympus'],
            ['key' => C::RESERVATIONS_MARGIN, 'value' => -5],
        ]])->assertStatus(422)->assertJsonValidationErrors(['configurations.0.value', 'configurations.1.value']);
        $this->assertSame('Asia/Kuwait', $this->business->fresh()->getConfig(C::TIMEZONE));
    }

    public function test_owner_saves_the_whole_settings_page(): void
    {
        $this->business->setConfig(C::QR_ONESIGNAL_USER_AUTH_KEY, self::SECRET);
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $settings = [C::TIMEZONE => 'Asia/Kuwait', C::RESERVATIONS_MARGIN => 3600, C::CHECK_IN_AT => '14:00', C::CHECK_OUT_AT => '12:00',
            C::IS_24_MODE => false, C::ALLOW_RESERVATION_MARGIN => true, C::QR_ONESIGNAL_APP_ID => 'e10f4b59-0d80-4eee-bc35-847c473a720d',
            C::QR_ONESIGNAL_REST_API_KEY => '********CRET', C::QR_ONESIGNAL_USER_AUTH_KEY => '********CRET'];
        $page = fn($settings) => ['model' => Business::class, 'configurations' =>
            collect($settings)->map(fn($value, $key) => ['key' => $key, 'value' => $value])->values()->all()];
        $saved = $this->postJson($this->url(), $page($settings))->assertOk()->collect()->pluck('value', 'key')->all();
        $this->assertEquals(['RESERVATIONS_MARGIN' => '3600', 'is24Mode' => '0', 'ALLOW_RESERVATION_MARGIN' => '1'] + $settings, $saved);
        $this->assertSame('0', $saved['is24Mode']);
        $this->assertSame(self::SECRET, $this->business->fresh()->getConfig(C::QR_ONESIGNAL_REST_API_KEY));

        // the page sends back what it got
        $this->assertEquals($saved, $this->postJson($this->url(), $page($saved))->assertOk()->collect()->pluck('value', 'key')->all());

        foreach ([C::CHECK_IN_AT => '25:00', C::CHECK_OUT_AT => 'noon', C::IS_24_MODE => 'maybe', C::ALLOW_RESERVATION_MARGIN => 5] as $key => $value)
            $this->postJson($this->url(), $page([$key => $value]))->assertStatus(422)->assertJsonValidationErrors('configurations.0.value');
    }

    public function test_hotel_weekend_nights_are_days_of_the_week(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        foreach (['7', 'friday', '4,', '4;5'] as $invalid) {
            $this->postJson($this->url(), ['configurations' => [['key' => C::HOTEL_WEEKEND_NIGHTS, 'value' => $invalid]]])
                ->assertStatus(422)->assertJsonValidationErrors('configurations.0.value');
        }
        $this->postJson($this->url(), ['configurations' => [['key' => C::HOTEL_WEEKEND_NIGHTS, 'value' => '5, 6']]])->assertOk();
        $this->assertSame('5, 6', $this->business->fresh()->getConfig(C::HOTEL_WEEKEND_NIGHTS));
    }

    public function test_staff_without_settings_permission_cannot_set(): void
    {
        Sanctum::actingAs($this->cashier, [], 'sanctum');
        $this->postJson($this->url(), ['configurations' => [['key' => C::TIMEZONE, 'value' => 'Europe/London']]])
            ->assertForbidden();
        $this->assertSame('Asia/Kuwait', $this->business->fresh()->getConfig(C::TIMEZONE));
    }

    public function test_migration_encrypts_existing_plain_secrets(): void
    {
        DB::table('configurations')->where('key', C::QR_ONESIGNAL_REST_API_KEY)->update(['value' => 'legacy-plain']);
        $this->assertSame('legacy-plain', $this->business->fresh()->getConfig(C::QR_ONESIGNAL_REST_API_KEY));

        $migration = require database_path('migrations/2026_12_07_000001_encrypt_secret_business_configurations.php');
        $migration->up();
        $migration->up(); // running twice doesn't double-encrypt

        $stored = DB::table('configurations')->where('key', C::QR_ONESIGNAL_REST_API_KEY)->value('value');
        $this->assertSame('legacy-plain', Crypt::decryptString($stored));
        $this->assertSame('legacy-plain', $this->business->fresh()->getConfig(C::QR_ONESIGNAL_REST_API_KEY));
        $this->assertSame('Asia/Kuwait', DB::table('configurations')->where('key', C::TIMEZONE)->value('value'));
    }
}
