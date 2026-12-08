<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Billing reminders already sent, so the daily run sends each one once
        Schema::create('billing_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');
            $table->string('stage', 20);
            $table->string('key', 120); // stage + subscription + the date it is about
            $table->string('email')->nullable();
            $table->timestamp('sent_at');
            $table->unique(['business_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_reminders');
    }
};
