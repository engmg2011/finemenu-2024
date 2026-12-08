<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Set while the business is suspended for not paying: only those suspensions are lifted
        // automatically (never one an admin set)
        Schema::table('business', function (Blueprint $table) {
            $table->timestamp('billing_suspended_at')->nullable()->after('status_changed_at');
        });
        // When a payment started failing: the grace period counts from here
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->timestamp('past_due_at')->nullable()->after('canceled_at');
        });
    }

    public function down(): void
    {
        Schema::table('business', function (Blueprint $table) {
            $table->dropColumn('billing_suspended_at');
        });
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->dropColumn('past_due_at');
        });
    }
};
