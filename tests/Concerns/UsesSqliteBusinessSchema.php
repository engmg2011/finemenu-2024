<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * In-memory SQLite with just the tables the tenancy tests touch.
 * The real migration set is MySQL-only, so it is not run here; keep the
 * columns below in step with the migrations they mirror.
 *
 * Run with Xdebug off, otherwise a listening IDE pauses PHP on the first line:
 *   XDEBUG_MODE=off DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit tests/Feature
 */
trait UsesSqliteBusinessSchema
{
    protected function setUpBusinessSchema(array $roles = []): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            // never clear the developer's real response cache from tests
            'responsecache.cache_store' => 'array']);
        app('db')->purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('password');
            $t->string('phone')->nullable(); $t->string('currency')->nullable(); $t->string('type')->nullable();
            $t->unsignedBigInteger('business_id')->nullable(); $t->text('control')->nullable();
            $t->boolean('dashboard_access')->default(false); $t->boolean('is_employee')->default(false);
            $t->string('registration_source')->nullable(); $t->unsignedBigInteger('created_by_user_id')->nullable();
            $t->timestamp('email_verified_at')->nullable(); $t->timestamp('phone_verified_at')->nullable();
            $t->string('profile_photo_path')->nullable(); $t->timestamp('deleted_at')->nullable(); $t->string('civil_id', 2048)->nullable();
            $t->rememberToken(); $t->timestamps();
        });
        Schema::create('business', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->unsignedBigInteger('user_id'); $t->string('slug')->nullable();
            $t->string('type')->nullable(); $t->boolean('app_hidden')->default(false); $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('business_id')->nullable(); $t->string('slug')->nullable(); $t->timestamps();
        });
        foreach (['menus', 'diet_plans'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('business_id')->nullable();
                $t->timestamp('last_updated_at')->nullable(); $t->timestamps();
            });
        }
        Schema::create('categories', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('business_id')->nullable();
            $t->unsignedBigInteger('menu_id')->nullable(); $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('type')->nullable(); $t->integer('sort')->nullable(); $t->timestamps();
        });
        Schema::create('items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('category_id')->nullable(); $t->unsignedBigInteger('business_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable(); $t->integer('sort')->nullable(); $t->timestamps();
        });
        Schema::create('media', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('src');
            $t->string('type')->default('image'); $t->string('mediable_type');
            $t->unsignedInteger('mediable_id'); $t->integer('sort')->nullable(); $t->timestamps();
        });
        Schema::create('localization', function (Blueprint $t) {
            $t->id(); $t->string('localizable_type'); $t->unsignedBigInteger('localizable_id');
            $t->string('locale')->nullable(); $t->string('name')->nullable();
            $t->text('description')->nullable(); $t->timestamps();
        });
        Schema::create('contacts', function (Blueprint $t) {
            $t->id(); $t->string('contactable_type'); $t->unsignedBigInteger('contactable_id');
            $t->string('key')->nullable(); $t->string('media')->nullable(); $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('settings', function (Blueprint $t) {
            $t->id(); $t->string('key'); $t->text('data')->nullable(); $t->string('settable_type');
            $t->unsignedInteger('settable_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->timestamps();
        });
        Schema::create('invoices', function (Blueprint $t) {
            $t->id(); $t->decimal('amount', 12, 3)->default(0); $t->text('data')->nullable();
            $t->string('external_link')->nullable(); $t->string('reference_id')->nullable(); $t->text('note')->nullable();
            $t->string('type')->nullable(); $t->string('status')->nullable(); $t->timestamp('status_changed_at')->nullable();
            $t->string('payment_type')->nullable(); $t->unsignedBigInteger('reservation_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable(); $t->unsignedBigInteger('order_line_id')->nullable();
            $t->unsignedBigInteger('invoice_by_id')->nullable(); $t->unsignedBigInteger('invoice_for_id')->nullable();
            $t->unsignedBigInteger('business_id')->nullable(); $t->unsignedBigInteger('branch_id')->nullable();
            $t->timestamp('paid_at')->nullable(); $t->timestamp('due_at')->nullable(); $t->text('description')->nullable();
            $t->timestamps();
        });
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->string('orderable_type')->nullable(); $t->unsignedBigInteger('orderable_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('device_id')->nullable();
            $t->unsignedBigInteger('business_id')->nullable();
            $t->string('status')->nullable(); $t->boolean('paid')->default(false); $t->text('note')->nullable();
            $t->timestamps();
        });
        Schema::create('areas', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('business_id')->nullable(); $t->unsignedBigInteger('branch_id')->nullable();
            $t->timestamps();
        });
        Schema::create('seats', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('area_id')->nullable(); $t->unsignedBigInteger('business_id')->nullable();
            $t->unsignedInteger('sort')->default(0);
        });
        Schema::create('order_lines', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('order_id')->nullable(); $t->timestamps();
        });
        Schema::create('discounts', function (Blueprint $t) {
            $t->id(); $t->string('discountable_type')->nullable(); $t->unsignedBigInteger('discountable_id')->nullable();
            $t->timestamps();
        });
        // Polymorphic parents of media / settings / locales: needed so the tenant scope's queries run
        foreach (['events' => 'eventable', 'addons' => 'addonable', 'services' => 'serviceable',
                     'contents' => 'contentable', 'prices' => 'priceable'] as $table => $morph) {
            if (Schema::hasTable($table)) continue;
            Schema::create($table, function (Blueprint $t) use ($morph) {
                $t->id(); $t->string("{$morph}_type")->nullable(); $t->unsignedBigInteger("{$morph}_id")->nullable();
                $t->timestamps();
            });
        }
        foreach (['diet_plan_subscriptions', 'landing_pages'] as $table) {
            if (Schema::hasTable($table)) continue;
            Schema::create($table, function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('business_id')->nullable(); $t->timestamps();
            });
        }
        // Billing: PlanGate reads the business's current plan on business routes
        if (!Schema::hasTable('plans')) {
            Schema::create('plans', function (Blueprint $t) {
                $t->id(); $t->string('slug')->unique(); $t->string('name'); $t->decimal('price', 10, 3)->default(0);
                $t->string('currency', 3)->default('USD'); $t->string('interval', 10)->default('month');
                $t->json('limits')->nullable(); $t->json('features')->nullable(); $t->boolean('is_public')->default(true);
                $t->boolean('is_active')->default(true); $t->json('provider_ids')->nullable(); $t->timestamps();
            });
            Schema::create('business_subscriptions', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('business_id'); $t->unsignedBigInteger('plan_id')->nullable();
                $t->string('status', 20); $t->timestamp('trial_ends_at')->nullable();
                $t->timestamp('current_period_start')->nullable(); $t->timestamp('current_period_end')->nullable();
                $t->timestamp('canceled_at')->nullable(); $t->timestamp('past_due_at')->nullable(); $t->string('provider', 20)->nullable();
                $t->string('provider_subscription_id')->nullable(); $t->timestamps();
            });
        }
        if (!Schema::hasTable('pages')) {
            Schema::create('pages', function (Blueprint $t) {
                $t->id(); $t->string('slug')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
                $t->integer('sort')->nullable(); $t->unsignedBigInteger('business_id')->nullable();
                $t->unsignedBigInteger('branch_id')->nullable(); $t->timestamps();
            });
        }
        if (!Schema::hasTable('landing_page_widgets')) {
            Schema::create('landing_page_widgets', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('landing_page_id')->nullable(); $t->timestamps();
            });
        }
        Schema::create('reservations', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('business_id')->nullable(); $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('reserved_for_id')->nullable(); $t->unsignedBigInteger('reserved_by_id')->nullable();
            $t->string('reservable_type')->nullable(); $t->unsignedBigInteger('reservable_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable(); $t->unsignedBigInteger('order_line_id')->nullable();
            $t->unsignedBigInteger('follower_id')->nullable(); $t->unsignedBigInteger('seat_id')->nullable();
            $t->dateTime('from')->nullable(); $t->dateTime('to')->nullable(); $t->string('status')->nullable();
            $t->text('data')->nullable(); $t->timestamps();
        });
        Schema::create('holidays', function (Blueprint $t) {
            $t->id(); $t->dateTime('from')->nullable(); $t->dateTime('to')->nullable();
            $t->unsignedBigInteger('business_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->timestamps();
        });
        Schema::create('audits', function (Blueprint $t) {
            $t->id(); $t->string('service_type')->nullable(); $t->unsignedBigInteger('service_id')->nullable();
            $t->text('message')->nullable(); $t->text('request')->nullable(); $t->text('data')->nullable();
            $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('business_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable(); $t->timestamps();
        });
        Schema::create('login_sessions', function (Blueprint $t) {
            $t->id(); $t->string('login_session')->unique(); $t->unsignedBigInteger('branch_id')->nullable();
            $t->date('valid_until'); $t->dateTime('expires_at')->nullable();
            $t->string('type')->nullable(); $t->dateTime('used_at')->nullable(); $t->timestamps();
        });
        Schema::create('devices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('token_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable(); $t->string('type')->nullable();
            $t->string('device_name')->nullable(); $t->text('os')->nullable(); $t->text('onesignal_token')->nullable();
            $t->string('version')->nullable(); $t->text('info')->nullable(); $t->timestamp('last_active')->nullable();
            $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable(); $t->timestamps();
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

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach ($roles as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }
    }

    protected function makeUser(string $email, ?int $businessId, ?string $role = null, array $extra = []): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('secret-123'),
                'business_id' => $businessId] + $extra);
        if ($role) $user->assignRole($role);
        return $user;
    }
}
