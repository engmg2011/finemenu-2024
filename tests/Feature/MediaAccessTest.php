<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Media;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/**
 * Cross-business isolation for the media endpoints.
 * Uses an in-memory SQLite DB with only the tables it needs,
 * so it does not depend on the full (MySQL) migration set.
 */
class MediaAccessTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private User $ownerA;
    private User $ownerB;
    private Media $mediaA;
    private Media $mediaB;
    private Item $itemA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER]);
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
