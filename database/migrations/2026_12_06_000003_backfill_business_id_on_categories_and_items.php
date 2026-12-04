<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Menus are now read through the tenant scope, which hides rows whose business_id is NULL.
 * Categories that belong to a menu must therefore carry the menu's business_id (platform
 * feature categories have no menu and stay NULL), and items follow their category.
 * Defensive: business_id is set on create, but older rows may have missed it.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::update('UPDATE categories SET business_id = (
            SELECT menus.business_id FROM menus WHERE menus.id = categories.menu_id
        ) WHERE business_id IS NULL AND menu_id IS NOT NULL');

        // Sub-categories without a menu take their parent's business. Done in PHP: a
        // self-referencing UPDATE ... SELECT is rejected by MySQL (error 1093).
        // Three passes cover three nesting levels.
        for ($i = 0; $i < 3; $i++) {
            $rows = DB::table('categories as c')
                ->join('categories as p', 'p.id', '=', 'c.parent_id')
                ->whereNull('c.business_id')->whereNotNull('p.business_id')
                ->select('c.id', 'p.business_id')->get();
            if ($rows->isEmpty()) break;
            foreach ($rows->groupBy('business_id') as $businessId => $group) {
                DB::table('categories')->whereIn('id', $group->pluck('id'))->update(['business_id' => $businessId]);
            }
        }

        DB::update('UPDATE items SET business_id = (
            SELECT categories.business_id FROM categories WHERE categories.id = items.category_id
        ) WHERE business_id IS NULL AND category_id IS NOT NULL');
    }

    public function down(): void
    {
        // Data backfill only: nothing to undo
    }
};
