<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the user was last told by email that their kept documents will be deleted (COMPLIANCE: RET-03,
     * Jana 2026-12-23). It counts only if it is later than last_active_at: a visit starts the year again.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('kept_documents_warned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('kept_documents_warned_at');
        });
    }
};
