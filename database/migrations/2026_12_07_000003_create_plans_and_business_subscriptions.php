<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform billing, independent of the payment gateway:
 *  - plans: what a business can buy (price per interval, limits, modules);
 *  - business_subscriptions: a business's plan over time; the latest row is the current one.
 * Existing businesses are put on a free, unlimited `legacy` plan that never expires.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name');
            $table->decimal('price', 10, 3)->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('interval', 10)->default('month'); // month | year
            $table->json('limits')->nullable();   // {"branches": 3, "staff": 10, "items": 500}; missing/null = unlimited
            $table->json('features')->nullable(); // modules on this plan; null = all
            $table->boolean('is_public')->default(true); // offered on the pricing page
            $table->boolean('is_active')->default(true); // can be subscribed to
            $table->json('provider_ids')->nullable(); // gateway plan ids, e.g. {"paypal": "P-..."}
            $table->timestamps();
        });

        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status', 20); // trialing | active | past_due | canceled
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable(); // null = never ends (legacy, manual)
            $table->timestamp('canceled_at')->nullable();
            $table->string('provider', 20)->nullable(); // paypal | hesabe | manual
            $table->string('provider_subscription_id')->nullable();
            $table->timestamps();

            $table->foreign('business_id')->references('id')->on('business')->onDelete('cascade');
            $table->foreign('plan_id')->references('id')->on('plans')->onDelete('set null');
            $table->index(['business_id', 'id']);
            $table->index(['status', 'current_period_end']);
            $table->unique(['provider', 'provider_subscription_id']);
        });

        $now = now();
        $legacyId = DB::table('plans')->insertGetId([
            'slug' => 'legacy', 'name' => 'Legacy', 'price' => 0, 'currency' => 'USD', 'interval' => 'month',
            'limits' => null, 'features' => null, 'is_public' => false, 'is_active' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('business')->orderBy('id')->select('id')->chunk(500, function ($businesses) use ($legacyId, $now) {
            DB::table('business_subscriptions')->insert($businesses->map(fn($b) => [
                'business_id' => $b->id, 'plan_id' => $legacyId, 'status' => 'active', 'provider' => 'manual',
                'current_period_start' => $now, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_subscriptions');
        Schema::dropIfExists('plans');
    }
};
