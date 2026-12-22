<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * users.deleted_at was never used: an account is deleted for good, and a soft delete is not a
     * deletion (COMPLIANCE: DATA-01, RET-04). Approved by Jana on 2026-12-20.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('deleted_at')->nullable();
        });
    }
};
