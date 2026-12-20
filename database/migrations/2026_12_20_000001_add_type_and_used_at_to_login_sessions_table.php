<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A login QR now carries its role on the server (it used to be read from the URL)
 * and works only once (`used_at` is set by the login that uses it).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('login_sessions', function (Blueprint $table) {
            $table->string('type', 20)->nullable();
            $table->dateTime('used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('login_sessions', function (Blueprint $table) {
            $table->dropColumn(['type', 'used_at']);
        });
    }
};
