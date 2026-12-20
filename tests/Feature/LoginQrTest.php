<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Device;
use App\Models\LoginSession;
use App\Models\User;
use App\Repository\Eloquent\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Scanning a login QR: one use, role fixed by the server, and never a login from a browser. */
class LoginQrTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['supervisor', 'kitchen', 'cashier', 'driver', RolesConstants::BUSINESS_OWNER] as $role)
            Role::findOrCreate($role, 'web');
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.dev', 'password' => bcrypt('secret-123')]);
        $this->business = Business::create(['name' => 'Biz', 'user_id' => $this->owner->id]);
        $this->owner->forceFill(['business_id' => $this->business->id])->save();
        $this->owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $this->branch = Branch::create(['business_id' => $this->business->id, 'slug' => 'main']);
    }

    private function url(?Branch $branch = null): string
    {
        $branch ??= $this->branch;
        return "/api/business/{$branch->business_id}/branches/{$branch->id}/login-qr";
    }

    private function code(string $type = 'supervisor'): string
    {
        app(UserRepository::class)->createLoginQr($this->business->id, $this->branch->id, $type);
        return LoginSession::latest('id')->value('login_session');
    }

    public function test_app_logs_in_once_with_a_post(): void
    {
        $token = $this->code();
        $response = $this->postJson($this->url(), ['token' => $token, 'device_name' => 'tab-1'])->assertOk();

        $this->assertNotEmpty($response->json('user.token'));
        $device = Device::where('device_name', 'tab-1')->first();
        $this->assertSame($this->branch->id, (int) $device->branch_id);
        $this->assertSame('supervisor', $device->type);

        $this->postJson($this->url(), ['token' => $token])->assertStatus(400);
        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_browser_gets_a_page_and_nothing_is_created(): void
    {
        $token = $this->code();
        $users = User::count();
        $query = '?' . http_build_query(['token' => $token, 'type' => 'supervisor']);

        $this->get($this->url() . $query, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])
            ->assertOk()->assertSee('Scan this code from the app')->assertDontSee($token);
        $this->call('HEAD', $this->url() . $query, [], [], [], ['HTTP_ACCEPT' => '*/*'])->assertOk();

        $this->assertSame($users, User::count());
        $this->assertSame(0, PersonalAccessToken::count());
        $this->postJson($this->url(), ['token' => $token])->assertOk(); // the code still works
    }

    public function test_old_apps_log_in_with_get_until_switched_off(): void
    {
        $get = fn() => $this->get($this->url() . '?' . http_build_query(['token' => $this->code(), 'type' => 'supervisor']),
            ['Accept' => '*/*']);
        $get()->assertOk()->assertJsonPath('message', 'Logged in successfully');

        config(['login_qr.allow_get_login' => false]);
        $get()->assertStatus(405);
        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_role_comes_from_the_code_not_the_request(): void
    {
        $response = $this->postJson($this->url(), ['token' => $this->code('kitchen'), 'type' => 'supervisor'])->assertOk();
        $user = User::find($response->json('user.id'));
        $this->assertSame('kitchen', $user->type);
        $this->assertTrue($user->hasRole('kitchen'));
        $this->assertFalse($user->hasRole('supervisor'));
        $this->assertSame('kitchen', $response->json('device.type'));
    }

    public function test_expired_unknown_and_other_branch_codes_are_refused(): void
    {
        $token = $this->code();
        $other = Branch::create(['business_id' => $this->business->id, 'slug' => 'other']);
        $this->postJson($this->url($other), ['token' => $token])->assertStatus(400);
        $this->postJson("/api/business/999/branches/{$this->branch->id}/login-qr", ['token' => $token])->assertNotFound();
        $this->postJson($this->url(), ['token' => 'nope'])->assertStatus(400);
        $this->travel(16)->minutes();
        $this->postJson($this->url(), ['token' => $token])->assertStatus(400);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_failed_login_does_not_use_up_the_code(): void
    {
        $token = $this->code();
        Role::where('name', 'supervisor')->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $users = User::count();
        $this->postJson($this->url(), ['token' => $token])->assertStatus(500);
        $this->assertNull(LoginSession::where('login_session', $token)->value('used_at'));
        $this->assertSame($users, User::count());
    }

    public function test_creating_a_code(): void
    {
        Sanctum::actingAs($this->owner);
        $path = fn($branch) => "/api/business/{$this->business->id}/branches/{$branch}/create-login-qr";
        $this->getJson($path($this->branch->id))->assertOk();
        $this->assertSame('supervisor', LoginSession::latest('id')->value('type'));
        $this->getJson($path($this->branch->id) . '?type=cashier')->assertOk();
        $this->assertSame('cashier', LoginSession::latest('id')->value('type'));
        $this->getJson($path($this->branch->id) . '?type=admin')->assertStatus(422);

        $foreign = Branch::create(['business_id' => Business::create(['name' => 'B2', 'user_id' => $this->owner->id])->id, 'slug' => 'b2']);
        $this->assertContains($this->getJson($path($foreign->id))->status(), [403, 404]);
    }

    public function test_staff_without_permission_cannot_create_a_code(): void
    {
        $staff = User::create(['name' => 'Cook', 'email' => 'cook@test.dev', 'password' => bcrypt('secret-123'),
            'business_id' => $this->business->id]);
        $staff->assignRole('kitchen');
        Sanctum::actingAs($staff);
        $this->getJson("/api/business/{$this->business->id}/branches/{$this->branch->id}/create-login-qr")->assertForbidden();
        $this->assertSame(0, LoginSession::count());
    }

    public function test_app_link_files(): void
    {
        $this->get('/.well-known/apple-app-site-association')->assertNotFound();
        $this->get('/.well-known/assetlinks.json')->assertNotFound();
        config(['login_qr.ios_app_ids' => ['TEAM.com.x'], 'login_qr.android_apps' => ['com.x=AA:BB', 'com.x=CC:DD']]);
        $this->get('/.well-known/apple-app-site-association')->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('applinks.details.0.appIDs', ['TEAM.com.x']);
        $this->get('/.well-known/assetlinks.json')->assertOk()
            ->assertJsonPath('0.target.sha256_cert_fingerprints', ['AA:BB', 'CC:DD']);
    }
}
