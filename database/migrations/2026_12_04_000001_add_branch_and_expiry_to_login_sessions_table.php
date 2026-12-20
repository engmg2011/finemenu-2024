<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QR login sessions were valid forever and for any branch:
 * `valid_until` is a DATE column and was compared the wrong way round.
 * Sessions are now bound to one branch and expire at `expires_at`.
 * Existing rows have no branch / expiry, so every old QR code stops working.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('login_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id')->nullable()->after('login_session');
            $table->dateTime('expires_at')->nullable()->after('valid_until');
            $table->index(['login_session', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::table('login_sessions', function (Blueprint $table) {
            $table->dropIndex(['login_session', 'branch_id']);
            $table->dropColumn(['branch_id', 'expires_at']);
        });
    }
};
