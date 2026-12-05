<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columns the code writes that no migration created (they exist in production from manual
 * changes): users.type (QR sub-users) and devices.branch_id / type / version (QR devices).
 * A database built from migrations alone (a new environment or tenant) broke QR login.
 * Every column is only added when missing, so existing databases are unaffected.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'type')) {
                $table->string('type')->nullable();
            }
        });
        Schema::table('devices', function (Blueprint $table) {
            if (!Schema::hasColumn('devices', 'branch_id')) {
                $table->unsignedBigInteger('branch_id')->nullable();
            }
            if (!Schema::hasColumn('devices', 'type')) {
                $table->string('type')->nullable();
            }
            if (!Schema::hasColumn('devices', 'version')) {
                $table->string('version')->nullable();
            }
        });
    }

    public function down(): void
    {
        // Not reversible safely: on existing databases these columns predate this migration
    }
};
