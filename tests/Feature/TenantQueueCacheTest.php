<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Http\Middleware\SetTenantFromRoute;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Menu;
use App\Services\CachingService;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\ResponseCache\Middlewares\CacheResponse;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/** Records the tenant a queued job runs under. */
class TenantProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = TenantContext::id();
    }
}

/**
 * Queued work keeps its tenant; the response cache is cleared per tenant.
 */
class TenantQueueCacheTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private Business $bizA;
    private Business $bizB;
    private static int $renders = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema([RolesConstants::BUSINESS_OWNER]);
        $owner = $this->makeUser('owner@test.dev', null, RolesConstants::BUSINESS_OWNER);
        $this->bizA = Business::create(['name' => 'A', 'user_id' => $owner->id]);
        $this->bizB = Business::create(['name' => 'B', 'user_id' => $owner->id]);
        Branch::create(['business_id' => $this->bizA->id, 'slug' => 'branch-a']);
        Branch::create(['business_id' => $this->bizB->id, 'slug' => 'branch-b']);
        TenantProbeJob::$seen = [];
        self::$renders = 0;
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    // ---- queue ---------------------------------------------------------------------

    public function test_database_queue_job_runs_as_the_tenant_it_was_dispatched_under(): void
    {
        Schema::create('jobs', function (Blueprint $t) {
            $t->id(); $t->string('queue')->index(); $t->longText('payload'); $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable(); $t->unsignedInteger('available_at'); $t->unsignedInteger('created_at');
        });
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs']);

        // As a statement: PendingDispatch only queues when destroyed, which must happen inside the tenant
        TenantContext::run($this->bizA->id, function () {
            TenantProbeJob::dispatch();
        });
        TenantProbeJob::dispatch(); // no tenant

        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

        $this->assertSame([$this->bizA->id, null], TenantProbeJob::$seen);
        $this->assertNull(TenantContext::id(), 'worker leaves no tenant behind');
    }

    public function test_sync_job_inside_a_request_keeps_the_request_tenant(): void
    {
        config(['queue.default' => 'sync']);
        TenantContext::run($this->bizA->id, function () {
            TenantProbeJob::dispatch();
            $this->assertSame($this->bizA->id, TenantContext::id(), 'still the request tenant after the job');
        });
        $this->assertSame([$this->bizA->id], TenantProbeJob::$seen);
    }

    // ---- response cache -----------------------------------------------------------------

    private function cachedProbe(string $slug): int
    {
        return $this->getJson("/api/probe-cache/branches/$slug")->assertOk()->json('render');
    }

    public function test_menu_cache_is_cleared_per_business(): void
    {
        Route::get('api/probe-cache/branches/{slug}', fn() => ['render' => ++self::$renders])
            ->middleware([SetTenantFromRoute::class, CacheResponse::class]);
        $menuA = Menu::create(['business_id' => $this->bizA->id]);
        $menuB = Menu::create(['business_id' => $this->bizB->id]);

        $this->assertSame(1, $this->cachedProbe('branch-a'));
        $this->assertSame(1, $this->cachedProbe('branch-a'), 'served from cache');
        $this->assertSame(2, $this->cachedProbe('branch-b'));

        app(CachingService::class)->clearMenuCache(null, $this->bizA->id);

        $this->assertSame(3, $this->cachedProbe('branch-a'), 'A re-rendered');
        $this->assertSame(2, $this->cachedProbe('branch-b'), 'B still cached');
        $this->assertNotNull($menuA->fresh()->last_updated_at);
        $this->assertNull($menuB->fresh()->last_updated_at, 'B menus not bumped');

        app(CachingService::class)->clearMenuCache(); // unknown business: everything
        $this->assertSame(4, $this->cachedProbe('branch-a'));
        $this->assertSame(5, $this->cachedProbe('branch-b'));
    }

    public function test_purge_cache_is_admin_only(): void
    {
        $this->getJson('/api/purge-cache')->assertUnauthorized();
        Sanctum::actingAs($this->bizA->user, [], 'sanctum');
        $this->getJson('/api/purge-cache')->assertForbidden();
    }

    public function test_push_test_routes_are_admin_only(): void
    {
        $this->getJson('/api/send')->assertUnauthorized();
        $this->getJson('/api/sendOS')->assertUnauthorized();
        Sanctum::actingAs($this->bizA->user, [], 'sanctum');
        $this->getJson('/api/send')->assertForbidden();
        $this->getJson('/api/sendOS')->assertForbidden();
    }
}
