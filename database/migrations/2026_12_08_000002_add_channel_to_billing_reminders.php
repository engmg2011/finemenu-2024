<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Reminders also go by SMS to owners without an email address
        Schema::table('billing_reminders', function (Blueprint $table) {
            $table->string('channel', 10)->default('mail')->after('key');
            $table->string('phone', 20)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('billing_reminders', function (Blueprint $table) {
            $table->dropColumn(['channel', 'phone']);
        });
    }
};
