<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('hotel_services', function (Blueprint $table) {
            // bookings at the same time, null = no limit; applies only with a duration (minutes)
            $table->unsignedInteger('max_bookings')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hotel_services', function (Blueprint $table) {
            $table->dropColumn('max_bookings');
        });
    }
};
