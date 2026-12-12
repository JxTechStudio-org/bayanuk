<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The AI task of each event (App\Enums\AiTask), for the daily cost per task.
     * Null for uploads, and for AI events saved before this column existed.
     */
    public function up(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->string('task', 20)->nullable()->after('event');
        });
    }

    public function down(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->dropColumn('task');
        });
    }
};
