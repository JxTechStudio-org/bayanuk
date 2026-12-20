<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row each time a user gives a consent, closed by withdrawn_at when they withdraw it.
     * COMPLIANCE: CON-02 (one purpose per row), CON-03 (provable), CON-05 (withdrawal).
     */
    public function up(): void
    {
        Schema::create('consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('purpose', 30);
            $table->string('text_version', 20);
            $table->string('method', 20);
            $table->timestampTz('granted_at');
            $table->timestampTz('withdrawn_at')->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->index(['user_id', 'purpose']);
        });

        DB::statement("ALTER TABLE consents ADD CONSTRAINT consents_purpose_check CHECK (purpose IN ('ai_training', 'keep_documents'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('consents');
    }
};
