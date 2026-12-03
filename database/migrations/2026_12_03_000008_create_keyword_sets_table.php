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
        Schema::create('keyword_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('research_projects')->cascadeOnDelete();
            // Lifecycle mirrors PaperAnalysis: queued/running/done/failed.
            // A project keeps its keyword history; the latest set is shown.
            $table->enum('status', ['queued', 'running', 'done', 'failed'])->default('queued');
            // Generated variations, Bahasa Indonesia and English. Each item
            // is a plain search term — never a paper title, DOI, or author.
            $table->json('keywords_id')->nullable();
            $table->json('keywords_en')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('keyword_sets');
    }
};
