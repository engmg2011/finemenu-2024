<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Media;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Cross-business isolation for the media endpoints.
 * Uses an in-memory SQLite DB with only the tables it needs,
 * so it does not depend on the full (MySQL) migration set.
 */
class MediaAccessTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private Media $mediaA;
    private Media $mediaB;
    private Item $itemA;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        app('db')->purge('sqlite');
        $this->createSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER] as $r) {
            Role::create(['name' => $r, 'guard_name' => 'web']);
        }
        $a = Business::create(['name' => 'A', 'user_id' => 1]);
        $b = Business::create(['name' => 'B', 'user_id' => 2]);
        $this->ownerA = $this->makeUser('a@test.dev', $a->id, RolesConstants::BUSINESS_OWNER);
        $this->ownerB = $this->makeUser('b@test.dev', $b->id, RolesConstants::BUSINESS_OWNER);

        $catA = Category::create(['business_id' => $a->id]);
        $catB = Category::create(['business_id' => $b->id]);
        $this->itemA = Item::create(['category_id' => $catA->id]);
        $itemB = Item::create(['category_id' => $catB->id]);
        $this->mediaA = $this->makeMedia($this->itemA, $this->ownerA);
        $this->mediaB = $this->makeMedia($itemB, $this->ownerB);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('password');
            $t->string('phone')->nullable(); $t->unsignedBigInteger('business_id')->nullable();
            $t->text('control')->nullable(); $t->timestamps();
        });
        Schema::create('business', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->unsignedBigInteger('user_id'); $t->timestamps();
        });
        Schema::create('menus', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('business_id')->nullable(); $t->timestamps();
        });
        foreach (['branches', 'diet_plans'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('business_id')->nullable(); $t->timestamps();
            });
        }
        Schema::create('categories', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('business_id')->nullable();
            $t->unsignedBigInteger('menu_id')->nullable(); $t->timestamps();
        });
        Schema::create('items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('category_id')->nullable(); $t->timestamps();
        });
        Schema::create('media', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('src');
            $t->string('type')->default('image'); $t->string('mediable_type');
            $t->unsignedInteger('mediable_id'); $t->integer('sort')->nullable(); $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        Schema::create('localization', function (Blueprint $t) {
            $t->id(); $t->string('localizable_type'); $t->unsignedBigInteger('localizable_id');
            $t->string('locale')->nullable(); $t->string('name')->nullable();
            $t->text('description')->nullable(); $t->timestamps();
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('guard_name'); $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('guard_name'); $t->timestamps();
        });
        Schema::create('model_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id'); $t->string('model_type'); $t->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id'); $t->string('model_type'); $t->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id'); $t->unsignedBigInteger('role_id');
        });
    }

    private function makeUser(string $email, int $businessId, string $role): User
    {
        $u = User::create(['name' => $email, 'email' => $email, 'password' => 'x', 'business_id' => $businessId]);
        $u->assignRole($role);
        return $u;
    }

    private function makeMedia($mediable, User $uploader): Media
    {
        return Media::create([
            'user_id' => $uploader->id, 'src' => '/storage/x.png', 'type' => 'image',
            'mediable_type' => get_class($mediable), 'mediable_id' => $mediable->id,
        ]);
    }

    public function test_owner_can_manage_own_media_but_not_other_business_media(): void
    {
        $this->assertTrue($this->mediaA->isManageableBy($this->ownerA));
        $this->assertFalse($this->mediaB->isManageableBy($this->ownerA));
    }

    public function test_scope_only_lists_own_business_media(): void
    {
        $ids = Media::manageableBy($this->ownerA)->pluck('id')->all();
        $this->assertSame([$this->mediaA->id], $ids);
    }

    public function test_cannot_target_other_business_models_or_arbitrary_classes(): void
    {
        $this->assertTrue(Media::userCanTarget($this->ownerA, Item::class, $this->itemA->id));
        $this->assertFalse(Media::userCanTarget($this->ownerB, Item::class, $this->itemA->id));
        $this->assertFalse(Media::userCanTarget($this->ownerA, \stdClass::class, 1));
        $this->assertFalse(Media::userCanTarget($this->ownerA, null, null));
    }

    public function test_admin_can_manage_any_media(): void
    {
        $admin = $this->makeUser('admin@test.dev', 999, RolesConstants::ADMIN);
        $this->assertTrue($this->mediaB->isManageableBy($admin));
    }

    public function test_http_other_business_media_is_404(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $this->getJson("/api/media/{$this->mediaB->id}")->assertNotFound();
        $this->postJson("/api/media/{$this->mediaB->id}/delete")->assertNotFound();
        $this->postJson("/api/media/{$this->mediaB->id}", ['src' => '/x', 'locales' => []])->assertNotFound();
        $this->assertNotNull(Media::find($this->mediaB->id));
    }

    public function test_http_own_media_is_readable_and_deletable(): void
    {
        Sanctum::actingAs($this->ownerA, [], 'sanctum');
        $r = $this->getJson("/api/media/{$this->mediaA->id}");
        $r->assertOk();
        $this->postJson("/api/media/{$this->mediaA->id}/delete")->assertOk();
        $this->assertNull(Media::find($this->mediaA->id));
    }

    public function test_http_cannot_attach_media_to_other_business_model(): void
    {
        Sanctum::actingAs($this->ownerB, [], 'sanctum');
        $this->postJson('/api/media', [
            'src' => '/x.png', 'type' => 'image', 'locales' => [],
            'mediable_type' => Item::class, 'mediable_id' => $this->itemA->id,
        ])->assertForbidden();
    }
}
