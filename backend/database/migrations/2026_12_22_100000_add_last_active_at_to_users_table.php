<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the user last opened their account. Kept documents are deleted after a year without a visit
     * (COMPLIANCE: RET-03, Jana 2026-12-22). No earlier record exists, so for the accounts of today the
     * year starts when this migration runs, and nothing is deleted too early.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('last_active_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_active_at');
        });
    }
};
