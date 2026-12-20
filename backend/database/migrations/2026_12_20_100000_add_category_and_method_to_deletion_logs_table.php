<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every deletion is logged, not only documents: what was deleted (the category, never the content),
     * when, how and why (COMPLIANCE: RET-05). Existing rows are documents deleted with hard_delete.
     * A rejected document loses its content at once (COMPLIANCE: DATA-05): new reason document_rejected.
     */
    public function up(): void
    {
        Schema::table('deletion_logs', function (Blueprint $table) {
            $table->string('data_category', 30)->default('document');
            $table->string('method', 20)->default('hard_delete');
            $table->integer('record_count')->default(1);
            $table->uuid('document_id')->nullable()->change();
            $table->boolean('file_deleted')->nullable()->change();
            $table->index('deleted_at');
        });

        DB::statement('ALTER TABLE deletion_logs DROP CONSTRAINT deletion_logs_reason_check');
        DB::statement("ALTER TABLE deletion_logs ADD CONSTRAINT deletion_logs_reason_check CHECK (reason IN ('user_request', 'retention_expired', 'account_deleted', 'document_rejected'))");
        DB::statement("ALTER TABLE deletion_logs ADD CONSTRAINT deletion_logs_data_category_check CHECK (data_category IN ('document', 'document_content', 'account', 'usage_events', 'login_tokens', 'account_deletion_codes', 'deletion_logs', 'data_subject_requests', 'audit_logs'))");
        DB::statement("ALTER TABLE deletion_logs ADD CONSTRAINT deletion_logs_method_check CHECK (method IN ('hard_delete', 'unlink'))");
        DB::statement('ALTER TABLE deletion_logs ADD CONSTRAINT deletion_logs_record_count_check CHECK (record_count > 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE deletion_logs DROP CONSTRAINT deletion_logs_record_count_check');
        DB::statement('ALTER TABLE deletion_logs DROP CONSTRAINT deletion_logs_method_check');
        DB::statement('ALTER TABLE deletion_logs DROP CONSTRAINT deletion_logs_data_category_check');
        DB::statement('ALTER TABLE deletion_logs DROP CONSTRAINT deletion_logs_reason_check');

        // Rows that are not documents cannot go back to the old shape.
        DB::table('deletion_logs')->where('data_category', '!=', 'document')->delete();
        DB::statement("ALTER TABLE deletion_logs ADD CONSTRAINT deletion_logs_reason_check CHECK (reason IN ('user_request', 'retention_expired', 'account_deleted'))");

        Schema::table('deletion_logs', function (Blueprint $table) {
            $table->dropIndex(['deleted_at']);
            $table->uuid('document_id')->nullable(false)->change();
            $table->boolean('file_deleted')->nullable(false)->change();
            $table->dropColumn(['data_category', 'method', 'record_count']);
        });
    }
};
