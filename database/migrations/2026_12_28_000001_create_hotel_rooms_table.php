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
        Schema::create('hotel_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('units')->default(1);
            $table->json('unit_names')->nullable();
            $table->unsignedBigInteger('insurance')->nullable();
            $table->unsignedInteger('bedrooms')->nullable();
            $table->unsignedInteger('max_guests')->nullable();
            // relations
            $table->unsignedBigInteger("item_id")->unique();
            $table->foreign("item_id")->references("id")->on('items')->onDelete("cascade");
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hotel_rooms');
    }
};
