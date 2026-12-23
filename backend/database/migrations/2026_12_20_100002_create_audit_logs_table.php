<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who viewed, changed or deleted personal data, when, and which kind, never the data itself
     * (COMPLIANCE: SEC-04). user_id has no foreign key, so the entry survives an account deletion.
     * A trigger refuses any UPDATE: an entry is never changed. OR REPLACE, because migrate:fresh
     * drops the tables but not the function. Rows are only deleted at the end of
     * their retention period (records:purge-expired).
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('user_id')->nullable()->index();
            $table->string('actor', 10);
            $table->string('action', 10);
            $table->string('data_type', 30);
            $table->uuid('subject_id')->nullable();
            $table->timestampTz('created_at')->index();
        });

        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_actor_check CHECK (actor IN ('user', 'guest'))");
        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_action_check CHECK (action IN ('view', 'export', 'update', 'delete'))");
        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_data_type_check CHECK (data_type IN ('document_file', 'document', 'account', 'consents', 'account_data'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_refuse_update() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'audit_logs entries cannot be changed';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
                FOR EACH ROW EXECUTE FUNCTION audit_logs_refuse_update();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_refuse_update()');
    }
};
