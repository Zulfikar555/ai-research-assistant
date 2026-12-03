<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mendeley_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('research_projects')->cascadeOnDelete();
            $table->foreignId('saved_paper_id')->nullable()->constrained('saved_papers')->cascadeOnDelete();
            $table->string('direction', 10); // import | export
            $table->string('status', 10); // done | failed | partial
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->string('message', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'direction', 'created_at']);
            $table->index(['project_id', 'direction', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mendeley_sync_logs');
    }
};
