<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every request a user makes about their own data, with its dates (COMPLIANCE: RGT-02, RGT-04).
     * user_id has no foreign key, so the record of an account deletion survives it, like usage_events.
     */
    public function up(): void
    {
        Schema::create('data_subject_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->nullable()->index();
            $table->string('type', 20);
            $table->string('channel', 20);
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('due_at');
            $table->timestampTz('closed_at')->nullable();
        });

        DB::statement("ALTER TABLE data_subject_requests ADD CONSTRAINT data_subject_requests_type_check CHECK (type IN ('export', 'delete', 'withdraw_consent'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('data_subject_requests');
    }
};
