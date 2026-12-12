<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The responses that describe the logged-in user say whether they are a platform admin. */
class IsAdminFlagTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Role::findOrCreate(RolesConstants::ADMIN, 'web');
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.dev', 'password' => bcrypt('secret-123')]);
        $this->admin->assignRole(RolesConstants::ADMIN);
        $this->user = User::create(['name' => 'User', 'email' => 'user@test.dev', 'password' => bcrypt('secret-123')]);
    }

    public function test_login_says_whether_the_user_is_admin(): void
    {
        $this->postJson('/api/auth/login', ['email' => 'admin@test.dev', 'password' => 'secret-123'])
            ->assertOk()->assertJsonPath('is_admin', true);
        $this->postJson('/api/auth/login', ['email' => 'user@test.dev', 'password' => 'secret-123'])
            ->assertOk()->assertJsonPath('is_admin', false);
    }

    public function test_current_user_endpoints_say_whether_the_user_is_admin(): void
    {
        Sanctum::actingAs($this->admin, [], 'sanctum');
        $this->getJson('/api/user')->assertOk()->assertJsonPath('is_admin', true)->assertJsonPath('id', $this->admin->id);
        $this->getJson('/api/users/info')->assertOk()->assertJsonPath('is_admin', true);

        Sanctum::actingAs($this->user, [], 'sanctum');
        $this->getJson('/api/user')->assertOk()->assertJsonPath('is_admin', false);
        $this->getJson('/api/users/info')->assertOk()->assertJsonPath('is_admin', false);
    }

    public function test_the_flag_is_not_saved_on_the_user(): void
    {
        Sanctum::actingAs($this->user, [], 'sanctum');
        $this->postJson('/api/users/' . $this->user->id, ['name' => 'Renamed', 'is_admin' => true]);
        $this->assertFalse($this->user->fresh()->hasRole(RolesConstants::ADMIN));
        $this->getJson('/api/user')->assertJsonPath('is_admin', false);
    }
}
