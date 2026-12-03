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
        Schema::create('research_comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('research_projects')->cascadeOnDelete();
            // The saved papers this comparison covers (JSON list of ids).
            $table->json('saved_paper_ids');
            $table->enum('status', ['queued', 'running', 'done', 'failed'])->default('queued');
            $table->text('summary')->nullable();
            // Deterministic table built from existing analyses:
            // {papers: [...], rows: [{aspect, cells: {saved_paper_id: text}}]}.
            $table->json('comparison_table')->nullable();
            // Gap candidates proposed by the LLM from the compared sources.
            // Each item: {title, description, basis_paper_ids: [...]}.
            // Explicitly CANDIDATES, not facts.
            $table->json('gap_candidates')->nullable();
            $table->enum('quality_status', ['pending', 'passed', 'flagged', 'failed'])->default('pending');
            $table->json('quality_notes')->nullable();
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
        Schema::dropIfExists('research_comparisons');
    }
};
