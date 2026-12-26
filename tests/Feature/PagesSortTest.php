<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Middleware\RoleMiddleware;
use Tests\TestCase;

class PagesSortTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The full migrations need MySQL, so only the tables used here are created, in memory
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug');
            $table->integer('sort')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('branch_id');
            $table->timestamps();
        });
        Schema::create('localization', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->text('description')->nullable();
            $table->string('locale');
            $table->morphs('localizable');
            $table->timestamps();
        });

        $this->withoutMiddleware(RoleMiddleware::class);
        $user = new User();
        $user->id = 1;
        $user->business_id = 1;
        Sanctum::actingAs($user);
    }

    private function page(int $sort, int $businessId = 1, int $branchId = 1): int
    {
        return Page::create(['slug' => 'page', 'sort' => $sort, 'user_id' => 1,
            'business_id' => $businessId, 'branch_id' => $branchId])->id;
    }

    public function test_pages_are_listed_in_the_sorted_order(): void
    {
        [$a, $b, $c] = [$this->page(1), $this->page(2), $this->page(3)];

        $this->postJson('/api/business/1/branches/1/pages/sort', ['sortedIds' => [$b, $c, $a]])
            ->assertOk()->assertExactJson([true]);

        foreach (['pages', 'pages/filter'] as $path) {
            $response = $this->getJson("/api/business/1/branches/1/$path")->assertOk();
            $this->assertSame([$b, $c, $a], array_column($response->json('data'), 'id'));
        }
    }

    public function test_pages_of_another_branch_or_business_are_not_sorted(): void
    {
        $otherBranch = $this->page(7, 1, 2);
        $otherBusiness = $this->page(8, 2, 3);

        $this->postJson('/api/business/1/branches/1/pages/sort', ['sortedIds' => [$otherBranch, $otherBusiness]])
            ->assertOk();
        $this->postJson('/api/business/2/branches/3/pages/sort', ['sortedIds' => [$otherBusiness]])
            ->assertForbidden();

        $this->assertSame(7, Page::find($otherBranch)->sort);
        $this->assertSame(8, Page::find($otherBusiness)->sort);
    }

    public function test_sorted_ids_are_required(): void
    {
        $this->postJson('/api/business/1/branches/1/pages/sort')
            ->assertUnprocessable()->assertJsonValidationErrors('sortedIds');
    }
}
