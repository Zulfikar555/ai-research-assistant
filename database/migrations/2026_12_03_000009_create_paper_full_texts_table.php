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
        Schema::create('paper_full_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('paper_id')->constrained()->cascadeOnDelete()->unique();
            // Where the PDF came from: the provider's own open-access link
            // (e.g. OpenAlex best_oa_location) or a fresh Unpaywall lookup.
            // Only legal open-access PDFs are ever downloaded.
            $table->enum('source', ['provider', 'unpaywall'])->nullable();
            $table->string('source_url', 2048)->nullable();
            // pending: queued for fetch; running: downloading/extracting;
            // ready: extracted text stored; failed: fetch/extraction error;
            // unavailable: no legal open-access PDF exists for this paper.
            $table->enum('status', ['pending', 'running', 'ready', 'failed', 'unavailable'])->default('pending');
            // Extracted text, capped at ai.full_text.max_stored_chars.
            // LONGTEXT on MySQL; plain TEXT on SQLite (tests).
            $table->longText('text')->nullable();
            $table->unsignedInteger('text_chars')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index('paper_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('paper_full_texts');
    }
};
