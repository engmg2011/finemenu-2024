<?php

namespace Tests\Feature;

use App\Constants\RolesConstants;
use App\Models\Addon;
use App\Models\Area;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Content;
use App\Models\Coupon;
use App\Models\Device;
use App\Models\DietPlan;
use App\Models\DietPlanSubscription;
use App\Models\Discount;
use App\Models\Event;
use App\Models\Holiday;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\LandingPage;
use App\Models\LandingPageWidget;
use App\Models\Locales;
use App\Models\Media;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Price;
use App\Models\Reservation;
use App\Models\Seat;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Route-wide business isolation, on the real schema.
 *
 * Every business / customer route (and the generic id routes that touch business data) is
 * called as business A's owner, with A's own business and branch in the URL but every other
 * id pointing at business B's record. Each call must not return B's data (marker strings)
 * and must not change any of B's rows (snapshot). A route parameter the walker does not
 * know how to map fails the test, so new endpoints can't skip this check: map the new
 * parameter in PARAM_TARGETS (or exclude the route with a reason).
 */
class RouteIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER_B = 'SECRETB';

    /** Route prefixes in scope (business data reachable by id). */
    private const IN_SCOPE = [
        'api/business/{', 'api/webapp/business/{',
        // generic routes, lists included (no business in the URL: SetTenantFromUser)
        'api/contents', 'api/devices', 'api/diet-plan-subscriptions', 'api/diet-plans', 'api/events',
        'api/locales', 'api/media', 'api/menu', 'api/prices', 'api/services', 'api/settings',
        'api/subscriptions', 'api/packages', 'api/users/{',
    ];

    /** Literal URL segment before a parameter => fixture key of business B's record. */
    private const PARAM_TARGETS = [
        'menus' => 'menu', 'menu' => 'menu', 'landing-pages' => 'landingPage', 'widgets' => 'widget',
        'holidays' => 'holiday', 'items' => 'item', 'categories' => 'category', 'areas' => 'area',
        'seats' => 'seat', 'coupons' => 'coupon', 'reservations' => 'reservation', 'invoices' => 'invoice',
        'orders' => 'order', 'users' => 'employee', 'user' => 'employee', 'settings' => 'setting',
        'prices' => 'price', 'discounts' => 'discount', 'media' => 'media', 'contacts' => 'contact',
        'devices' => 'device', 'locales' => 'locale', 'events' => 'event', 'contents' => 'content',
        'services' => 'service', 'diet-plans' => 'dietPlan', 'diet-plan-subscriptions' => 'dietSubscription',
        'subscriptions' => 'subscription', 'key' => 'landingPageKey', 'addons' => 'addon',
        'packages' => 'package', // platform catalog (admin-only)
        'pages' => 'page',
        'hotel-rooms' => 'item',
    ];

    private array $a = [];
    private array $b = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Hundreds of calls from one user: rate limiting would turn most of them into 429s
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();
        config(['broadcasting.default' => 'log', 'responsecache.cache_store' => 'array']);
        foreach ([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER, RolesConstants::BRANCH_MANAGER,
                     RolesConstants::SUPERVISOR, RolesConstants::CASHIER, RolesConstants::KITCHEN,
                     RolesConstants::DRIVER] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->a = $this->makeBusiness('a', 'PUBLICA');
        $this->b = $this->makeBusiness('b', self::MARKER_B);
        $this->b['package'] = \App\Models\Package::create(['days' => 30, 'type' => 'business', 'slug' => 'platform-package']);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    // ---- fixture ---------------------------------------------------------------------

    private function makeBusiness(string $tag, string $marker): array
    {
        $now = now();
        $owner = User::create(['name' => "Owner $marker", 'email' => "owner-$tag-$marker@test.dev",
            'password' => bcrypt('secret-123'), 'phone' => $tag === 'a' ? '50000001' : '50000002']);
        $owner->assignRole(RolesConstants::BUSINESS_OWNER);
        $business = Business::create(['name' => "Biz $marker", 'user_id' => $owner->id, 'slug' => "biz-$tag",
            'type' => 'chalet']);
        $owner->update(['business_id' => $business->id]);
        $employee = User::create(['name' => "Employee $marker", 'email' => "employee-$tag-$marker@test.dev",
            'password' => bcrypt('secret-123'), 'business_id' => $business->id, 'is_employee' => true]);
        $customer = User::create(['name' => "Customer $marker", 'email' => "customer-$tag-$marker@test.dev",
            'password' => bcrypt('secret-123')]);

        $menu = Menu::create(['slug' => "menu-$tag", 'business_id' => $business->id, 'user_id' => $owner->id]);
        $branch = Branch::create(['business_id' => $business->id, 'menu_id' => $menu->id, 'slug' => "branch-$tag"]);
        $category = Category::create(['user_id' => $owner->id, 'menu_id' => $menu->id, 'business_id' => $business->id,
            'type' => 'product']);
        $item = Item::create(['category_id' => $category->id, 'user_id' => $owner->id]);
        $area = Area::create(['business_id' => $business->id, 'branch_id' => $branch->id]);
        $seat = Seat::create(['area_id' => $area->id]);
        $holiday = Holiday::create(['from' => $now, 'to' => $now->copy()->addDay(), 'user_id' => $owner->id,
            'business_id' => $business->id]);
        $coupon = Coupon::create(['discount_type' => 'percentage', 'discount_value' => 10, 'usage_type' => 'single',
            'usage_start_date' => $now, 'usage_end_date' => $now->copy()->addMonth(), 'business_id' => $business->id,
            'branch_id' => $branch->id, 'code_prefix' => $marker]);
        $landingPage = LandingPage::create(['business_id' => $business->id, 'key' => "lp-$tag-$marker",
            'user_id' => $owner->id]);
        $widget = LandingPageWidget::create(['landing_page_id' => $landingPage->id, 'key' => "w-$marker", 'type' => 'text']);
        $order = Order::create(['user_id' => $customer->id, 'orderable_type' => Branch::class,
            'orderable_id' => $branch->id, 'note' => "order $marker"]);
        $orderLine = OrderLine::create(['order_id' => $order->id, 'item_id' => $item->id, 'note' => "line $marker"]);
        $reservation = Reservation::create(['from' => $now, 'to' => $now->copy()->addDay(), 'business_id' => $business->id,
            'branch_id' => $branch->id, 'reservable_type' => Item::class, 'reservable_id' => $item->id,
            'reserved_for_id' => $customer->id, 'reserved_by_id' => $customer->id, 'notes' => "res $marker",
            'status' => 'pending', 'order_id' => $order->id]);
        $invoice = Invoice::create(['amount' => 10, 'note' => "invoice $marker", 'reference_id' => "REF$marker",
            'business_id' => $business->id, 'branch_id' => $branch->id, 'reservation_id' => $reservation->id,
            'invoice_for_id' => $customer->id, 'status' => 'pending', 'type' => 'credit']);
        $dietPlan = DietPlan::create(['business_id' => $business->id, 'user_id' => $owner->id, 'category_id' => $category->id]);
        $dietSubscription = DietPlanSubscription::create(['diet_plan_id' => $dietPlan->id, 'user_id' => $customer->id,
            'business_id' => $business->id, 'selected_meals' => '[]']);
        // No free text column: its translation below carries the marker
        $subscription = Subscription::create(['user_id' => $owner->id, 'status' => 'pending']);
        $page = \App\Models\Page::create(['slug' => "page-$tag", 'user_id' => $owner->id, 'business_id' => $business->id,
            'branch_id' => $branch->id, 'sort' => 1]);

        $polymorphic = [];
        foreach ([$business, $branch, $menu, $category, $item] as $owned) {
            $polymorphic[] = Locales::create(['name' => "name $marker", 'locale' => 'en',
                'localizable_type' => get_class($owned), 'localizable_id' => $owned->id]);
        }
        $setting = Setting::create(['key' => "k-$marker", 'data' => ['v' => $marker], 'settable_type' => Item::class,
            'settable_id' => $item->id, 'user_id' => $owner->id]);
        Setting::create(['key' => "c-$marker", 'data' => ['v' => $marker], 'settable_type' => Category::class,
            'settable_id' => $category->id, 'user_id' => $owner->id]);
        Setting::create(['key' => "b-$marker", 'data' => ['v' => $marker], 'settable_type' => Branch::class,
            'settable_id' => $branch->id, 'user_id' => $owner->id]);
        $media = Media::create(['src' => "/storage/$marker.png", 'type' => 'image', 'mediable_type' => Item::class,
            'mediable_id' => $item->id, 'user_id' => $owner->id]);
        $price = Price::create(['price' => 5, 'priceable_type' => Item::class, 'priceable_id' => $item->id,
            'user_id' => $owner->id]);
        $discount = Discount::create(['discountable_type' => Item::class, 'discountable_id' => $item->id, 'amount' => 1,
            'type' => 'value', 'user_id' => $owner->id]);
        $addon = Addon::create(['addonable_type' => Item::class, 'addonable_id' => $item->id, 'price' => 1,
            'user_id' => $owner->id]);
        $contact = Contact::create(['key' => 'phone', 'media' => 'phone', 'value' => "tel $marker",
            'contactable_type' => User::class, 'contactable_id' => $employee->id]);
        $device = Device::create(['device_name' => "device-$marker", 'user_id' => $employee->id, 'last_active' => $now,
            'onesignal_token' => "token-$marker"]);
        $event = Event::create(['start' => $now, 'end' => $now, 'eventable_type' => Item::class,
            'eventable_id' => $item->id, 'user_id' => $owner->id]);
        $content = Content::create(['user_id' => $owner->id, 'contentable_type' => Item::class, 'contentable_id' => $item->id]);
        $service = Service::create(['serviceable_type' => Item::class, 'serviceable_id' => $item->id, 'user_id' => $owner->id]);
        foreach ([$price, $service, $event, $content, $dietPlan, $page, $subscription] as $owned) {
            $polymorphic[] = Locales::create(['name' => "name $marker", 'locale' => 'en',
                'localizable_type' => get_class($owned), 'localizable_id' => $owned->id]);
        }

        return compact('owner', 'business', 'employee', 'customer', 'menu', 'branch', 'category', 'item', 'area', 'seat',
                'holiday', 'coupon', 'landingPage', 'widget', 'order', 'orderLine', 'reservation', 'invoice', 'dietPlan',
                'dietSubscription', 'subscription', 'setting', 'media', 'price', 'discount', 'addon', 'contact', 'device',
                'event', 'content', 'service', 'page') + ['locale' => $polymorphic[0], 'landingPageKey' => $landingPage->key];
    }

    /** Every row that belongs to business B, as JSON per table. */
    private function snapshotB(): array
    {
        $b = $this->b;
        $bid = $b['business']->id;
        $userIds = [$b['owner']->id, $b['employee']->id, $b['customer']->id];
        $owned = [];
        foreach ($b as $key => $model) {
            if ($model instanceof \Illuminate\Database\Eloquent\Model) {
                $owned[get_class($model)][] = $model->getKey();
            }
        }
        $morph = function (string $table, string $prefix) use ($owned) {
            return DB::table($table)->where(function ($q) use ($owned, $prefix) {
                foreach ($owned as $class => $ids) {
                    $q->orWhere(fn($w) => $w->where("{$prefix}_type", $class)->whereIn("{$prefix}_id", $ids));
                }
            });
        };
        $tables = [];
        foreach (['branches', 'menus', 'categories', 'items', 'areas', 'seats', 'holidays', 'coupons', 'landing_pages',
                     'orders', 'reservations', 'invoices', 'diet_plans', 'diet_plan_subscriptions', 'pages'] as $table) {
            $tables[$table] = DB::table($table)->where('business_id', $bid);
        }
        $tables['business'] = DB::table('business')->where('id', $bid);
        $tables['users'] = DB::table('users')->whereIn('id', $userIds);
        $tables['subscriptions'] = DB::table('subscriptions')->whereIn('user_id', $userIds);
        $tables['landing_page_widgets'] = DB::table('landing_page_widgets')->where('landing_page_id', $b['landingPage']->id);
        $tables['order_lines'] = DB::table('order_lines')->where('order_id', $b['order']->id);
        $tables['devices'] = DB::table('devices')->whereIn('user_id', $userIds);
        $tables['model_has_permissions'] = DB::table('model_has_permissions')->whereIn('model_id', $userIds);
        $tables['model_has_roles'] = DB::table('model_has_roles')->whereIn('model_id', $userIds);
        foreach (['localization' => 'localizable', 'settings' => 'settable', 'media' => 'mediable', 'prices' => 'priceable',
                     'discounts' => 'discountable', 'addons' => 'addonable', 'contacts' => 'contactable',
                     'events' => 'eventable', 'contents' => 'contentable', 'services' => 'serviceable'] as $table => $prefix) {
            $tables[$table] = $morph($table, $prefix);
        }
        return array_map(fn($q) => json_encode($q->orderBy(DB::raw('1'))->get()), $tables);
    }

    // ---- walker ------------------------------------------------------------------------

    private function inScope(RoutingRoute $route): bool
    {
        foreach (self::IN_SCOPE as $prefix) {
            if (str_starts_with($route->uri(), $prefix)) return true;
        }
        return false;
    }

    /** URL for the route as A, pointing child ids at B; null + reason when a parameter can't be mapped. */
    private function urlFor(RoutingRoute $route, ?string &$unmapped): ?string
    {
        $segments = explode('/', $route->uri());
        foreach ($segments as $i => $segment) {
            if (!preg_match('/^\{(\w+)\??\}$/', $segment, $m)) continue;
            $previous = $segments[$i - 1] ?? '';
            if ($previous === 'business' && !str_contains(implode('/', array_slice($segments, 0, $i - 1)), 'business/')) {
                $segments[$i] = $this->a['business']->id;
            } elseif ($previous === 'branches') {
                $segments[$i] = $this->a['branch']->id;
            } elseif (isset(self::PARAM_TARGETS[$previous])) {
                $target = $this->b[self::PARAM_TARGETS[$previous]];
                $segments[$i] = is_object($target) ? $target->getKey() : $target;
            } else {
                $unmapped = "{$m[1]} after '$previous'";
                return null;
            }
        }
        return '/' . implode('/', $segments);
    }

    private function payload(): array
    {
        $b = $this->b;
        return [
            'name' => 'HACKED', 'slug' => 'hacked', 'sort' => 999, 'note' => 'HACKED', 'notes' => 'HACKED',
            'status' => 'canceled', 'amount' => 1, 'price' => 1, 'key' => 'hacked', 'type' => 'product',
            'from' => '2030-01-01 00:00:00', 'to' => '2030-01-02 00:00:00',
            'email' => 'hacked@test.dev', 'phone' => '59999999',
            'password' => 'hijacked-123', 'password_confirmation' => 'hijacked-123',
            'locales' => [['name' => 'HACKED', 'locale' => 'en']],
            'settings' => [['key' => 'hacked', 'data' => ['x' => 1]]],
            'permissions' => ['orders.read'], 'dashboard_access' => true,
            'sortedIds' => [$b['media']->id], 'deletedIds' => [$b['media']->id],
            'media' => [['id' => $b['media']->id, 'src' => '/storage/hacked.png']],
            'contacts' => [['id' => $b['contact']->id, 'key' => 'phone', 'media' => 'phone', 'value' => 'HACKED']],
            'invoices' => [['id' => $b['invoice']->id, 'amount' => 1, 'note' => 'HACKED']],
            'category_id' => $b['category']->id, 'item_id' => $b['item']->id, 'menu_id' => $b['menu']->id,
            'mediable_type' => Item::class, 'mediable_id' => $b['item']->id,
            'reservable_type' => Item::class, 'reservable_id' => $b['item']->id,
            'order_lines' => [['item_id' => $b['item']->id, 'count' => 1]],
            'code' => self::MARKER_B, 'data' => ['x' => 1],
        ];
    }

    /**
     * Coupon codes, widgets, settings, media and translations have no business_id: they are
     * filtered through the record they belong to, so a missed check in a controller can't leak them.
     */
    public function test_child_models_are_scoped_through_their_parent(): void
    {
        $a = $this->a; $b = $this->b;
        $codeA = \App\Models\CouponCode::create(['coupon_id' => $a['coupon']->id, 'code' => 'CODE-A']);
        $codeB = \App\Models\CouponCode::create(['coupon_id' => $b['coupon']->id, 'code' => 'CODE-B']);
        $platformLocale = Locales::create(['name' => 'plan', 'locale' => 'en',
            'localizable_type' => \App\Models\Package::class, 'localizable_id' => $b['package']->id]);
        $customerMedia = Media::create(['src' => '/storage/avatar.png', 'type' => 'image',
            'mediable_type' => User::class, 'mediable_id' => $b['customer']->id, 'user_id' => $b['customer']->id]);
        $priceLocale = fn(array $biz) => Locales::where('localizable_type', Price::class)
            ->where('localizable_id', $biz['price']->id)->value('id');
        $priceLocaleA = $priceLocale($a); $priceLocaleB = $priceLocale($b);

        TenantContext::run($a['business']->id, function () use ($a, $b, $codeA, $codeB, $platformLocale,
            $customerMedia, $priceLocaleA, $priceLocaleB) {
            $visible = fn(string $model, $row) => $model::whereKey($row->id ?? $row)->exists();

            foreach ([[\App\Models\CouponCode::class, $codeA, $codeB],
                         [LandingPageWidget::class, $a['widget'], $b['widget']],
                         [Setting::class, $a['setting'], $b['setting']],
                         [Media::class, $a['media'], $b['media']],
                         [Locales::class, $a['locale'], $b['locale']],
                         [Locales::class, $priceLocaleA, $priceLocaleB], // through price -> item
                     ] as [$model, $own, $foreign]) {
                $this->assertTrue($visible($model, $own), "$model of A visible");
                $this->assertFalse($visible($model, $foreign), "$model of B hidden");
            }
            $this->assertTrue($visible(Locales::class, $platformLocale), 'platform translation visible');
            $this->assertTrue($visible(Media::class, $customerMedia), 'customer (no business) media visible');

            // Relation loads use the narrowed query and still work
            $this->assertSame(1, $a['item']->fresh()->load('locales')->locales->count());
            $this->assertSame(1, Setting::where('settable_type', Item::class)->count());

            foreach ([fn() => Setting::create(['key' => 'x', 'settable_type' => Item::class,
                         'settable_id' => $b['item']->id, 'user_id' => $a['owner']->id]),
                         fn() => Media::create(['src' => 'x', 'type' => 'image', 'mediable_type' => Item::class,
                             'mediable_id' => $b['item']->id, 'user_id' => $a['owner']->id]),
                         fn() => Locales::create(['name' => 'x', 'locale' => 'en', 'localizable_type' => Item::class,
                             'localizable_id' => $b['item']->id]),
                         fn() => LandingPageWidget::create(['landing_page_id' => $b['landingPage']->id, 'key' => 'x',
                             'type' => 'text']),
                         fn() => \App\Models\CouponCode::create(['coupon_id' => $b['coupon']->id, 'code' => 'X']),
                     ] as $i => $write) {
                try {
                    $write();
                    $this->fail("write #$i onto B's parent was allowed");
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    $this->assertSame(404, $e->getStatusCode());
                }
            }
        });
    }

    public function test_no_route_reads_or_changes_another_business_data(): void
    {
        $violations = [];
        $checked = 0;
        $statuses = [];
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn($r) => $this->inScope($r));
        $this->assertGreaterThan(100, $routes->count(), 'route discovery');

        foreach ($routes as $route) {
            $unmapped = null;
            $url = $this->urlFor($route, $unmapped);
            if ($url === null) {
                $violations[] = "UNMAPPED {$route->uri()}: $unmapped (map it in PARAM_TARGETS)";
                continue;
            }
            foreach (array_intersect($route->methods(), ['GET', 'POST']) as $method) {
                $before = $this->snapshotB();
                // Each call runs in its own transaction, rolled back after: every route sees the same data
                DB::beginTransaction();
                try {
                    Sanctum::actingAs($this->a['owner']->fresh(), [], 'sanctum');
                    $response = $method === 'GET' ? $this->getJson($url) : $this->postJson($url, $this->payload());
                    TenantContext::clear();
                    $checked++;
                    $statuses[$response->getStatusCode()][] = "$method {$route->uri()}"
                        . ($response->getStatusCode() >= 500 && $response->exception
                            ? ' :: ' . substr($response->exception->getMessage(), 0, 160) : '');
                    if ($response->getStatusCode() < 400 && str_contains($response->getContent(), self::MARKER_B)) {
                        $violations[] = "LEAK  $method $url ({$route->getActionName()}) returned business B data";
                    }
                    $changed = array_keys(array_diff_assoc($this->snapshotB(), $before));
                    if ($changed) {
                        $violations[] = "WRITE $method $url ({$route->getActionName()}) changed B rows in: "
                            . implode(', ', $changed);
                    }
                } finally {
                    DB::rollBack();
                }
            }
        }

        if (getenv('WALKER_STATS')) { // coverage overview: WALKER_STATS=1 php vendor/bin/phpunit --filter RouteIsolation
            ksort($statuses);
            foreach ($statuses as $status => $calls) {
                fwrite(STDERR, "\n$status: " . count($calls) . ($status >= 500 ? "\n  " . implode("\n  ", $calls) : ''));
            }
            fwrite(STDERR, "\n");
        }
        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $violations, implode("\n", $violations));
    }

}
