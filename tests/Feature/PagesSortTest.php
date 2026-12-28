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

class PagesSortTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private Branch $otherBranch;
    private Branch $otherBusinessBranch;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate(RolesConstants::BUSINESS_OWNER, 'web');
        [$owner, $this->branch, $this->otherBranch] = $this->makeBusiness('a');
        [, $this->otherBusinessBranch] = $this->makeBusiness('b');
        Sanctum::actingAs($owner, [], 'sanctum');
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    /** An owner and the two branches of their business. */
    private function makeBusiness(string $tag): array
    {
        $owner = User::create(['name' => "Owner $tag", 'email' => "$tag@test.dev", 'password' => bcrypt('secret-123')]);
        $owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $business = Business::create(['name' => "Biz $tag", 'user_id' => $owner->id, 'slug' => "biz-$tag"]);
        $owner->update(['business_id' => $business->id]);
        $menu = Menu::create(['slug' => "menu-$tag", 'business_id' => $business->id, 'user_id' => $owner->id]);
        $branch = fn(int $n) => Branch::create(['business_id' => $business->id, 'menu_id' => $menu->id,
            'slug' => "branch-$tag-$n"]);
        return [$owner, $branch(1), $branch(2)];
    }

    private function page(int $sort, Branch $branch): int
    {
        return Page::create(['slug' => 'page', 'sort' => $sort, 'user_id' => $branch->business->user_id,
            'business_id' => $branch->business_id, 'branch_id' => $branch->id])->id;
    }

    private function url(Branch $branch, string $path): string
    {
        return "/api/business/{$branch->business_id}/branches/{$branch->id}/$path";
    }

    private function sortOf(int $pageId): int
    {
        return Page::withoutGlobalScopes()->find($pageId)->sort;
    }

    public function test_pages_are_listed_in_the_sorted_order(): void
    {
        [$a, $b, $c] = [$this->page(1, $this->branch), $this->page(2, $this->branch), $this->page(3, $this->branch)];

        $this->postJson($this->url($this->branch, 'pages/sort'), ['sortedIds' => [$b, $c, $a]])
            ->assertOk()->assertExactJson([true]);

        foreach (['pages', 'pages/filter'] as $path) {
            $response = $this->getJson($this->url($this->branch, $path))->assertOk();
            $this->assertSame([$b, $c, $a], array_column($response->json('data'), 'id'));
        }
    }

    public function test_pages_of_another_branch_or_business_are_not_sorted(): void
    {
        $otherBranch = $this->page(7, $this->otherBranch);
        $otherBusiness = $this->page(8, $this->otherBusinessBranch);

        $this->postJson($this->url($this->branch, 'pages/sort'), ['sortedIds' => [$otherBranch, $otherBusiness]])
            ->assertOk();
        $this->postJson($this->url($this->otherBusinessBranch, 'pages/sort'), ['sortedIds' => [$otherBusiness]])
            ->assertForbidden();

        $this->assertSame(7, $this->sortOf($otherBranch));
        $this->assertSame(8, $this->sortOf($otherBusiness));
    }

    public function test_sorted_ids_are_required(): void
    {
        $this->postJson($this->url($this->branch, 'pages/sort'))
            ->assertUnprocessable()->assertJsonValidationErrors('sortedIds');
    }
}
