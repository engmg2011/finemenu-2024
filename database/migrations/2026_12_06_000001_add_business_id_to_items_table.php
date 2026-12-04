<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Items only reached their business through their category, so they could not be
 * scoped per tenant directly. Add items.business_id, backfilled from the category
 * (or the category's menu when the category has no business_id). Item keeps it in
 * sync with its category from now on.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->unsignedBigInteger('business_id')->nullable()->after('category_id');
            $table->index('business_id');
        });

        // Portable backfill (MySQL and SQLite): correlated sub-queries
        DB::statement('UPDATE items SET business_id = (
            SELECT COALESCE(categories.business_id, menus.business_id)
            FROM categories LEFT JOIN menus ON menus.id = categories.menu_id
            WHERE categories.id = items.category_id
        ) WHERE business_id IS NULL AND category_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['business_id']);
            $table->dropColumn('business_id');
        });
    }
};
