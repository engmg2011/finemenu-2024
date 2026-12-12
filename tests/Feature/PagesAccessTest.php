<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Menu;
use App\Models\Page;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Branch pages: the owner manages their own; another business's pages are 404 and can't be moved. */
class PagesAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function makeBusiness(string $tag): array
    {
        $owner = User::create(['name' => "Owner $tag", 'email' => "$tag@test.dev", 'password' => bcrypt('secret-123')]);
        $owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $business = Business::create(['name' => "Biz $tag", 'user_id' => $owner->id, 'slug' => "biz-$tag"]);
        $owner->update(['business_id' => $business->id]);
        $menu = Menu::create(['slug' => "menu-$tag", 'business_id' => $business->id, 'user_id' => $owner->id]);
        $branch = Branch::create(['business_id' => $business->id, 'menu_id' => $menu->id, 'slug' => "branch-$tag"]);
        return [$owner, $business, $branch];
    }

    public function test_owner_manages_own_pages_and_not_others(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Role::findOrCreate(RolesConstants::BUSINESS_OWNER, 'web');
        [$ownerA, $a, $branchA] = $this->makeBusiness('a');
        [$ownerB, $b, $branchB] = $this->makeBusiness('b');
        $pageB = Page::create(['slug' => 'b-page', 'user_id' => $ownerB->id, 'business_id' => $b->id, 'branch_id' => $branchB->id, 'sort' => 1]);

        Sanctum::actingAs($ownerA, [], 'sanctum');
        $base = "/api/business/{$a->id}/branches/{$branchA->id}/pages";
        $id = $this->postJson($base, ['locales' => [['locale' => 'en', 'name' => 'About us', 'description' => 'Hi']]])
            ->assertOk()->json('id');
        $this->assertSame($a->id, Page::withoutGlobalScopes()->find($id)->business_id);

        $this->postJson("$base/$id", ['sort' => 5, 'business_id' => $b->id, 'branch_id' => $branchB->id,
            'locales' => [['locale' => 'en', 'name' => 'About']]])->assertOk();
        $page = Page::withoutGlobalScopes()->find($id);
        $this->assertSame([5, $a->id, $branchA->id], [$page->sort, $page->business_id, $page->branch_id], 'stays in its business and branch');

        $this->app['auth']->forgetGuards();
        $this->getJson($base . "/$id")->assertOk()->assertJsonPath('id', $id);
        $this->getJson($base)->assertOk()->assertJsonCount(1, 'data');

        // B's page through A's URL
        Sanctum::actingAs($ownerA, [], 'sanctum');
        $this->getJson("$base/{$pageB->id}")->assertNotFound();
        $this->postJson("$base/{$pageB->id}", ['sort' => 9])->assertNotFound();
        $this->postJson("$base/{$pageB->id}/delete")->assertNotFound();
        $this->assertSame(1, Page::withoutGlobalScopes()->find($pageB->id)->sort);

        $this->postJson("$base/$id/delete")->assertOk();
        $this->assertNull(Page::withoutGlobalScopes()->find($id));
    }
}
