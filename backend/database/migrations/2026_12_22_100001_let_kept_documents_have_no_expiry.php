<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * expires_at is null for the documents of a user who gave the keep_documents consent
     * (COMPLIANCE: RET-03, Jana 2026-12-22). Consents given before today apply from now on.
     * New deletion reason account_inactive: kept documents deleted after a year without a visit.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->timestampTz('expires_at')->nullable()->change();
        });

        DB::statement('ALTER TABLE deletion_logs DROP CONSTRAINT deletion_logs_reason_check');
        DB::statement("ALTER TABLE deletion_logs ADD CONSTRAINT deletion_logs_reason_check CHECK (reason IN ('user_request', 'retention_expired', 'account_deleted', 'document_rejected', 'account_inactive'))");

        // Not a document already expired, nor one rejected as not a contract (DATA-05).
        DB::statement(<<<'SQL'
            UPDATE documents SET expires_at = NULL
            FROM users
            WHERE documents.user_id = users.id
              AND users.keep_documents
              AND documents.expires_at > now()
              AND documents.status_detail IS DISTINCT FROM 'not_employment_document'
            SQL);
    }

    public function down(): void
    {
        // The old shape needs an expiry and has no reason for inactivity.
        DB::table('documents')->whereNull('expires_at')
            ->update(['expires_at' => now()->addDays((int) config('bayanuk.retention.user_days', 30))]);
        DB::table('deletion_logs')->where('reason', 'account_inactive')->update(['reason' => 'retention_expired']);

        DB::statement('ALTER TABLE deletion_logs DROP CONSTRAINT deletion_logs_reason_check');
        DB::statement("ALTER TABLE deletion_logs ADD CONSTRAINT deletion_logs_reason_check CHECK (reason IN ('user_request', 'retention_expired', 'account_deleted', 'document_rejected'))");

        Schema::table('documents', function (Blueprint $table) {
            $table->timestampTz('expires_at')->nullable(false)->change();
        });
    }
};
