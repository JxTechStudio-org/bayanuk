<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The cost of one answer (embedding the question and the answer call), as analyses.cost_usd is for
     * one analysis (Technical Plan section 6.5).
     */
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->decimal('cost_usd', 10, 5)->default(0)->after('output_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn('cost_usd');
        });
    }
};
