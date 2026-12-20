<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Device;
use App\Models\LoginSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * QR login on a database built from migrations only (users.type and devices.branch_id /
 * type / version used to exist only in production, added by hand).
 */
class RealSchemaQrLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_qr_login_works_on_a_fresh_database(): void
    {
        Role::findOrCreate(RolesConstants::SUPERVISOR, 'web');
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $business = Business::create(['name' => 'Biz', 'user_id' => $owner->id]);
        $branch = Branch::create(['business_id' => $business->id, 'slug' => 'main']);
        $session = LoginSession::create(['type' => 'supervisor', 'login_session' => bin2hex(random_bytes(16)), 'branch_id' => $branch->id,
            'valid_until' => now()->toDateString(), 'expires_at' => now()->addMinutes(10)]);

        $response = $this->getJson("/api/business/{$business->id}/branches/{$branch->id}/login-qr?"
            . http_build_query(['token' => $session->login_session, 'type' => 'supervisor', 'device_name' => 'tab-1']))
            ->assertOk();

        $this->assertSame('supervisor', User::find($response->json('user.id'))->type);
        $device = Device::where('device_name', 'tab-1')->first();
        $this->assertSame($branch->id, (int) $device->branch_id);
        $this->assertSame('supervisor', $device->type);
    }
}
