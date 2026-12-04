<?php

use App\Models\Branch;
use App\Models\Business;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders reached their business through `orderable` (a branch, or the business itself)
 * and seats through their area, so neither could be scoped per tenant directly.
 * Add business_id to both and backfill it. Package (subscription) orders are platform
 * level and keep business_id NULL.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('business_id')->nullable();
            $table->index('business_id');
        });
        Schema::table('seats', function (Blueprint $table) {
            $table->unsignedBigInteger('business_id')->nullable();
            $table->index('business_id');
        });

        DB::update('UPDATE orders SET business_id = (
            SELECT branches.business_id FROM branches WHERE branches.id = orders.orderable_id
        ) WHERE orderable_type = ? AND business_id IS NULL', [Branch::class]);
        DB::update('UPDATE orders SET business_id = orderable_id
            WHERE orderable_type = ? AND business_id IS NULL', [Business::class]);

        DB::update('UPDATE seats SET business_id = (
            SELECT areas.business_id FROM areas WHERE areas.id = seats.area_id
        ) WHERE business_id IS NULL AND area_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['business_id']);
            $table->dropColumn('business_id');
        });
        Schema::table('seats', function (Blueprint $table) {
            $table->dropIndex(['business_id']);
            $table->dropColumn('business_id');
        });
    }
};
