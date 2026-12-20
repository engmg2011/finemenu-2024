<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Device;
use App\Models\Invoice;
use App\Models\LoginSession;
use App\Models\Reservation;
use App\Models\User;
use App\Repository\Eloquent\InvoiceRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/**
 * Sub-user permissions, device ownership, platform admin role and invoice references.
 */
class AuditFixesTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private Business $bizA;
    private Branch $branchA;
    private User $ownerA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER,
            RolesConstants::SUPERVISOR, RolesConstants::DRIVER, RolesConstants::CASHIER, RolesConstants::KITCHEN]);
        $this->ownerA = $this->makeUser('owner-a@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $this->bizA = Business::create(['name' => 'A', 'user_id' => $this->ownerA->id]);
        $this->ownerA->update(['business_id' => $this->bizA->id]);
        $this->branchA = Branch::create(['business_id' => $this->bizA->id, 'slug' => 'a1']);
    }

    // ---- sub-user permissions ------------------------------------------------------

    private function assertSupervisorSet(User $user, int $branchId): void
    {
        $user = $user->fresh();
        $this->assertFalse($user->permissions->pluck('name')->contains("branch.$branchId"));
        foreach (['orders.read', 'orders.update', 'reservations.create', 'invoices.update', 'users.create'] as $p) {
            $this->assertTrue($user->checkPermissionTo("branch.$branchId.$p"), $p);
        }
        foreach (['users.delete', 'settings.update', 'business.update', 'branches.update', 'roles.update'] as $p) {
            $this->assertFalse($user->checkPermissionTo("branch.$branchId.$p"), $p);
        }
    }

    public function test_qr_supervisor_gets_explicit_permissions_not_the_branch_wildcard(): void
    {
        $session = LoginSession::create(['type' => 'supervisor', 'login_session' => bin2hex(random_bytes(16)), 'branch_id' => $this->branchA->id,
            'valid_until' => now()->toDateString(), 'expires_at' => now()->addMinutes(10)]);
        $response = $this->getJson("/api/business/{$this->bizA->id}/branches/{$this->branchA->id}/login-qr?"
            . http_build_query(['token' => $session->login_session, 'type' => 'supervisor']))->assertOk();
        $this->assertSupervisorSet(User::find($response->json('user.id')), $this->branchA->id);
        // device is recorded against the branch
        $this->assertSame($this->branchA->id, (int) Device::where('user_id', $response->json('user.id'))->value('branch_id'));
    }

    public function test_driver_gets_only_order_permissions(): void
    {
        $repo = app(\App\Repository\Eloquent\PermissionRepository::class);
        $driver = $this->makeUser('drv@test.dev', $this->bizA->id, RolesConstants::DRIVER);
        $repo->grantSubUserPermissions($this->branchA->id, $driver, 'driver');
        $driver = $driver->fresh();
        $this->assertTrue($driver->checkPermissionTo("branch.{$this->branchA->id}.orders.update"));
        $this->assertFalse($driver->checkPermissionTo("branch.{$this->branchA->id}.invoices.read"));
        $this->assertFalse($driver->checkPermissionTo("branch.{$this->branchA->id}.orders.delete"));
    }

    public function test_migration_converts_existing_sub_users_only(): void
    {
        $bare = "branch.{$this->branchA->id}";
        Permission::findOrCreate($bare, 'web');
        $supervisor = $this->makeUser('sup@test.dev', $this->bizA->id, RolesConstants::SUPERVISOR);
        $supervisor->givePermissionTo($bare);
        $this->ownerA->givePermissionTo($bare);

        $migration = require base_path('database/migrations/2026_12_05_000001_replace_sub_user_branch_wildcard_permissions.php');
        $migration->up();

        $this->assertSupervisorSet($supervisor, $this->branchA->id);
        $this->assertTrue($this->ownerA->fresh()->permissions->pluck('name')->contains($bare), 'owner untouched');

        $migration->down();
        $this->assertTrue($supervisor->fresh()->permissions->pluck('name')->contains($bare), 'down restores');
    }

    // ---- devices ----------------------------------------------------------------------

    public function test_device_name_cannot_take_over_another_users_device(): void
    {
        $victim = $this->makeUser('victim@test.dev', null);
        $device = Device::create(['user_id' => $victim->id, 'device_name' => 'kitchen-ipad', 'onesignal_token' => 'victim-token']);

        $attacker = $this->makeUser('attacker@test.dev', null);
        Sanctum::actingAs($attacker, [], 'sanctum');
        $this->postJson("/api/users/{$attacker->id}/devices", ['device_name' => 'kitchen-ipad', 'onesignal_token' => 'attacker-token'])
            ->assertOk();
        $fresh = $device->fresh();
        $this->assertSame($victim->id, (int) $fresh->user_id);
        $this->assertSame('victim-token', $fresh->onesignal_token);

        $this->postJson("/api/users/{$attacker->id}/devices/{$device->id}", ['onesignal_token' => 'x'])->assertNotFound();
        $this->assertSame('victim-token', $device->fresh()->onesignal_token);
    }

    public function test_devices_api_lists_only_own_devices_for_owners(): void
    {
        $other = $this->makeUser('other@test.dev', null);
        Device::create(['user_id' => $other->id, 'device_name' => 'theirs', 'onesignal_token' => 't']);
        $mine = Device::create(['user_id' => $this->ownerA->id, 'device_name' => 'mine']);
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $ids = collect($this->getJson('/api/devices')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$mine->id], $ids);
        $theirs = Device::where('device_name', 'theirs')->first();
        $this->getJson("/api/devices/{$theirs->id}")->assertNotFound();
        $this->postJson("/api/devices/{$theirs->id}/delete")->assertNotFound();
        $this->assertNotNull($theirs->fresh());
    }

    // ---- platform admin role ---------------------------------------------------------

    public function test_business_delete_is_admin_only_and_command_grants_admin(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->postJson("/api/business/{$this->bizA->id}/delete")->assertForbidden();
        $this->assertNotNull($this->bizA->fresh());

        Artisan::call('app:grant-platform-admin', ['email' => 'owner-a@test.dev']);
        $this->assertTrue($this->ownerA->fresh()->hasRole(RolesConstants::ADMIN));
        Artisan::call('app:grant-platform-admin', ['email' => 'owner-a@test.dev', '--revoke' => true]);
        $this->assertFalse($this->ownerA->fresh()->hasRole(RolesConstants::ADMIN));
    }

    // ---- invoices ------------------------------------------------------------------------

    public function test_invoice_reference_is_random_16_chars(): void
    {
        $refs = collect(range(1, 50))->map(fn() => InvoiceRepository::newReferenceId());
        $this->assertSame(50, $refs->unique()->count());
        $refs->each(fn($r) => $this->assertMatchesRegularExpression('/^[0-9A-Z]{16}$/', $r));
    }

    public function test_reservation_cannot_update_invoice_of_another_reservation(): void
    {
        $resId = DB::table('reservations')->insertGetId(['business_id' => $this->bizA->id, 'branch_id' => $this->branchA->id]);
        $foreign = Invoice::create(['business_id' => 999, 'branch_id' => 999, 'amount' => 50, 'note' => 'foreign',
            'reference_id' => 'FOREIGN']);
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $invoices = [['id' => $foreign->id, 'amount' => 1, 'note' => 'hijacked']];
        try {
            app(InvoiceRepository::class)->setForReservation(Reservation::find($resId), $invoices);
            $this->fail('expected 404');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertSame('foreign', $foreign->fresh()->note);
    }
}
