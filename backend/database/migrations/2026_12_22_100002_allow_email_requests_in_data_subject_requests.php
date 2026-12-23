<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Requests that arrive by email (COMPLIANCE: RGT-02, Jana 2026-12-22): two more types, access and
     * correct (RGT-01), and the channels allowed.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE data_subject_requests DROP CONSTRAINT data_subject_requests_type_check');
        DB::statement("ALTER TABLE data_subject_requests ADD CONSTRAINT data_subject_requests_type_check CHECK (type IN ('export', 'delete', 'withdraw_consent', 'access', 'correct'))");
        DB::statement("ALTER TABLE data_subject_requests ADD CONSTRAINT data_subject_requests_channel_check CHECK (channel IN ('in_app', 'email'))");
    }

    public function down(): void
    {
        // Rows with the new types cannot go back to the old shape.
        DB::table('data_subject_requests')->whereIn('type', ['access', 'correct'])->delete();

        DB::statement('ALTER TABLE data_subject_requests DROP CONSTRAINT data_subject_requests_channel_check');
        DB::statement('ALTER TABLE data_subject_requests DROP CONSTRAINT data_subject_requests_type_check');
        DB::statement("ALTER TABLE data_subject_requests ADD CONSTRAINT data_subject_requests_type_check CHECK (type IN ('export', 'delete', 'withdraw_consent'))");
    }
};
