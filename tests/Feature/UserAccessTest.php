<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\LoginSession;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/**
 * Cross-business isolation for user listing, QR login, user update and permissions.
 */
class UserAccessTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private Business $bizA;
    private Business $bizB;
    private Branch $branchA;
    private Branch $branchB;
    private User $ownerA;
    private User $ownerB;
    private User $employeeA;
    private User $driverA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema([
            RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER, RolesConstants::BRANCH_MANAGER,
            RolesConstants::SUPERVISOR, RolesConstants::DRIVER,
        ]);

        $this->ownerA = $this->makeUser('owner-a@test.dev', null, RolesConstants::BUSINESS_OWNER, ['phone' => '50000001']);
        $this->ownerB = $this->makeUser('owner-b@test.dev', null, RolesConstants::BUSINESS_OWNER, ['phone' => '50000002']);
        $this->bizA = Business::create(['name' => 'A', 'user_id' => $this->ownerA->id]);
        $this->bizB = Business::create(['name' => 'B', 'user_id' => $this->ownerB->id]);
        $this->ownerA->update(['business_id' => $this->bizA->id]);
        $this->ownerB->update(['business_id' => $this->bizB->id]);
        $this->branchA = Branch::create(['business_id' => $this->bizA->id, 'slug' => 'branch-a']);
        $this->branchB = Branch::create(['business_id' => $this->bizB->id, 'slug' => 'branch-b']);

        $this->employeeA = $this->makeUser('emp-a@test.dev', $this->bizA->id, null, ['is_employee' => true]);
        $this->driverA = $this->makeUser('driver-a@test.dev', $this->bizA->id, RolesConstants::DRIVER);
    }

    private function grant(User $user, string $permission): void
    {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }

    // ---- 1. Public routes -------------------------------------------------

    public function test_users_of_a_business_are_not_listed_without_auth(): void
    {
        $response = $this->getJson("/api/business/{$this->bizB->id}/branches/{$this->branchB->id}");
        $response->assertUnauthorized();
        $this->assertStringNotContainsString('owner-b@test.dev', $response->getContent());
    }

    public function test_public_employees_list_has_no_contact_details(): void
    {
        $response = $this->getJson("/api/business/{$this->bizA->id}/employees")->assertOk();
        $this->assertStringContainsString('emp-a@test.dev', $response->json('data.0.name'));
        $this->assertStringNotContainsString('"email"', $response->getContent());
        $this->assertStringNotContainsString('"phone"', $response->getContent());
    }

    private function loginSession(array $attributes): LoginSession
    {
        return LoginSession::create($attributes + [
            'type' => 'supervisor', 'login_session' => bin2hex(random_bytes(16)),
            'valid_until' => now()->toDateString(),
        ]);
    }

    private function qrLogin(LoginSession $session, Branch $branch, ?int $businessId = null)
    {
        $businessId ??= $branch->business_id;
        return $this->getJson("/api/business/{$businessId}/branches/{$branch->id}/login-qr?"
            . http_build_query(['token' => $session->login_session, 'type' => 'supervisor']));
    }

    public function test_valid_qr_logs_in_a_supervisor_for_that_branch(): void
    {
        $session = $this->loginSession(['branch_id' => $this->branchA->id, 'expires_at' => now()->addMinutes(10)]);
        $response = $this->qrLogin($session, $this->branchA)->assertOk();
        $this->assertNotEmpty($response->json('user.token'));
        $this->assertSame($this->bizA->id, (int) $response->json('user.business_id'));
    }

    public function test_expired_qr_is_rejected(): void
    {
        $session = $this->loginSession(['branch_id' => $this->branchA->id, 'expires_at' => now()->subMinute()]);
        $this->qrLogin($session, $this->branchA)->assertStatus(400);
    }

    public function test_legacy_qr_without_branch_or_expiry_is_rejected(): void
    {
        $session = $this->loginSession(['valid_until' => now()->subDays(30)->toDateString()]);
        $this->qrLogin($session, $this->branchA)->assertStatus(400);
    }

    public function test_qr_for_one_branch_cannot_log_into_another_business(): void
    {
        $session = $this->loginSession(['branch_id' => $this->branchA->id, 'expires_at' => now()->addMinutes(10)]);
        $this->qrLogin($session, $this->branchB)->assertStatus(400);
        // branch A under business B's id: rejected by SetTenantFromRoute before the controller
        $this->qrLogin($session, $this->branchA, $this->bizB->id)->assertNotFound();
        $this->assertFalse(User::where('business_id', $this->bizB->id)->where('is_employee', true)->exists());
    }

    public function test_owner_creates_qr_bound_to_own_branch(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson("/api/business/{$this->bizA->id}/branches/{$this->branchA->id}/create-login-qr")->assertOk();
        $session = LoginSession::latest('id')->first();
        $this->assertSame($this->branchA->id, (int) $session->branch_id);
        $this->assertTrue($session->expires_at > now() && $session->expires_at <= now()->addMinutes(16));
    }

    public function test_cannot_create_qr_for_other_business_branch_or_without_permission(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson("/api/business/{$this->bizA->id}/branches/{$this->branchB->id}/create-login-qr")->assertNotFound();

        Sanctum::actingAs($this->driverA, [], 'sanctum');
        $this->getJson("/api/business/{$this->bizA->id}/branches/{$this->branchA->id}/create-login-qr")->assertForbidden();
        $this->assertSame(0, LoginSession::count());
    }

    // ---- 2. User update / show ---------------------------------------------

    private function updateUser(User $actor, int $businessId, User $target, array $data)
    {
        Sanctum::actingAs($actor, [], 'sanctum');
        return $this->postJson("/api/business/{$businessId}/users/{$target->id}", $data);
    }

    private function newPassword(): array
    {
        return ['password' => 'hijacked-123', 'password_confirmation' => 'hijacked-123'];
    }

    public function test_staff_cannot_change_password_of_user_in_other_business(): void
    {
        $this->updateUser($this->driverA, $this->bizA->id, $this->ownerB, $this->newPassword())->assertNotFound();
        $this->assertFalse(Hash::check('hijacked-123', $this->ownerB->fresh()->password));
    }

    public function test_staff_without_users_permission_cannot_edit_colleagues(): void
    {
        $this->updateUser($this->driverA, $this->bizA->id, $this->employeeA, $this->newPassword())->assertForbidden();
        $this->updateUser($this->driverA, $this->bizA->id, $this->ownerA, $this->newPassword())->assertForbidden();
        $this->assertFalse(Hash::check('hijacked-123', $this->ownerA->fresh()->password));
    }

    public function test_manager_with_users_permission_edits_employee_but_not_owner(): void
    {
        $this->grant($this->driverA, "branch.{$this->branchA->id}.users.update");
        $this->updateUser($this->driverA, $this->bizA->id, $this->employeeA, ['name' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $this->employeeA->fresh()->name);

        $this->updateUser($this->driverA, $this->bizA->id, $this->ownerA, $this->newPassword())->assertForbidden();
    }

    public function test_owner_can_edit_own_employee(): void
    {
        $this->updateUser($this->ownerA, $this->bizA->id, $this->employeeA, $this->newPassword() + ['is_employee' => false])
            ->assertOk();
        $fresh = $this->employeeA->fresh();
        $this->assertTrue(Hash::check('hijacked-123', $fresh->password));
        $this->assertFalse((bool) $fresh->is_employee);
    }

    public function test_self_update_cannot_move_business_or_grant_access(): void
    {
        $this->updateUser($this->driverA, $this->bizA->id, $this->driverA, [
            'name' => 'Me',
            'business_id' => $this->bizB->id,
            'dashboard_access' => true,
            'is_employee' => true,
            'email_verified_at' => now()->toDateTimeString(),
        ])->assertOk();
        $fresh = $this->driverA->fresh();
        $this->assertSame('Me', $fresh->name);
        $this->assertSame($this->bizA->id, (int) $fresh->business_id);
        $this->assertFalse((bool) $fresh->dashboard_access);
        $this->assertFalse((bool) $fresh->is_employee);
        $this->assertNull($fresh->email_verified_at);
    }

    public function test_civil_id_is_editable_by_the_user_and_their_managers(): void
    {
        $this->updateUser($this->driverA, $this->bizA->id, $this->driverA, ['civil_id' => '290010112345'])->assertOk();
        $this->assertSame('290010112345', $this->driverA->fresh()->civil_id);

        $this->updateUser($this->ownerA, $this->bizA->id, $this->employeeA, ['civil_id' => '285123456789'])->assertOk();
        $this->assertSame('285123456789', $this->employeeA->fresh()->civil_id);

        // null clears it; a non-string is rejected
        $this->updateUser($this->driverA, $this->bizA->id, $this->driverA, ['civil_id' => null])->assertOk();
        $this->assertNull($this->driverA->fresh()->civil_id);
        $this->updateUser($this->driverA, $this->bizA->id, $this->driverA, ['civil_id' => ['x']])->assertStatus(400);

        // Not for a user of another business
        $this->updateUser($this->ownerB, $this->bizB->id, $this->employeeA, ['civil_id' => 'stolen'])->assertNotFound();
        $this->assertSame('285123456789', $this->employeeA->fresh()->civil_id);
    }

    public function test_show_user_of_other_business_is_404(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson("/api/business/{$this->bizA->id}/users/{$this->ownerB->id}")->assertNotFound();
        $this->getJson("/api/business/{$this->bizA->id}/users/{$this->employeeA->id}")->assertOk();
    }

    // ---- 3. Permissions ----------------------------------------------------

    private function setPermissions(User $actor, Branch $branch, User $target, int $businessId)
    {
        Sanctum::actingAs($actor, [], 'sanctum');
        return $this->postJson(
            "/api/business/{$businessId}/branches/{$branch->id}/permissions/user/{$target->id}/set",
            ['dashboard_access' => true, 'permissions' => ['reservations.read', 'invoices.update']]
        );
    }

    public function test_owner_cannot_grant_permissions_on_other_business_branch(): void
    {
        $this->setPermissions($this->ownerA, $this->branchB, $this->ownerA, $this->bizA->id)->assertNotFound();
        $this->assertFalse($this->ownerA->fresh()->checkPermissionTo("branch.{$this->branchB->id}.reservations.read"));
    }

    public function test_owner_cannot_change_permissions_of_other_business_user(): void
    {
        $this->setPermissions($this->ownerA, $this->branchA, $this->ownerB, $this->bizA->id)->assertNotFound();
    }

    public function test_owner_sets_permissions_for_own_employee(): void
    {
        $this->setPermissions($this->ownerA, $this->branchA, $this->employeeA, $this->bizA->id)->assertOk();
        $this->assertTrue($this->employeeA->fresh()->checkPermissionTo("branch.{$this->branchA->id}.reservations.read"));
    }

    public function test_reading_permissions_is_scoped_too(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson("/api/business/{$this->bizA->id}/branches/{$this->branchB->id}/permissions/user/{$this->employeeA->id}")
            ->assertNotFound();
        $this->getJson("/api/business/{$this->bizA->id}/branches/{$this->branchA->id}/permissions/user/{$this->ownerB->id}")
            ->assertNotFound();
    }
}
