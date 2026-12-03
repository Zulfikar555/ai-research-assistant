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
        Schema::create('paper_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('saved_paper_id')->constrained()->cascadeOnDelete();
            // Scope of the text the analysis is based on: abstract when the
            // stored paper has one, metadata only otherwise. 'full_text' is
            // reserved for a future legal full-text source; Phase 6 never
            // claims full-text analysis.
            $table->enum('input_scope', ['metadata', 'abstract', 'full_text'])->default('metadata');
            $table->enum('status', ['queued', 'running', 'done', 'failed'])->default('queued');
            $table->text('summary')->nullable();
            // Structured extraction, mirrored 1:1 by paper_analysis_evidences
            // (the traceability authority). Each item: {claim, evidence}.
            $table->json('methods')->nullable();
            $table->json('sample')->nullable();
            $table->json('results')->nullable();
            $table->json('limitations')->nullable();
            $table->unsignedTinyInteger('relevance_score')->nullable();
            $table->text('relevance_reason')->nullable();
            $table->enum('quality_status', ['pending', 'passed', 'flagged', 'failed'])->default('pending');
            $table->json('quality_notes')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['saved_paper_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('paper_analyses');
    }
};
