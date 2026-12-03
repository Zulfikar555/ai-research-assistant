<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paper_analyses', function (Blueprint $table): void {
            // Where the analysis was requested from ('web' or 'telegram').
            $table->string('requested_via', 20)->nullable()->after('saved_paper_id');
            // Telegram chat id to notify when the analysis finishes.
            // Null for web-requested analyses (no notification).
            $table->string('notify_chat_id', 30)->nullable()->after('requested_via');
        });
    }

    public function down(): void
    {
        Schema::table('paper_analyses', function (Blueprint $table): void {
            $table->dropColumn(['requested_via', 'notify_chat_id']);
        });
    }
};
