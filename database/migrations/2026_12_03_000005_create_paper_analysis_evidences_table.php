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
        Schema::create('paper_analysis_evidences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('paper_analysis_id')->constrained()->cascadeOnDelete();
            $table->enum('section', ['methods', 'sample', 'results', 'limitations']);
            $table->text('claim');
            // Where the claim comes from: 'abstrak' (with character offset
            // when the quote is found verbatim) or 'metadata'.
            $table->string('locator', 100);
            $table->text('quote');
            $table->string('source_field', 50);
            $table->timestamps();

            $table->index(['paper_analysis_id', 'section']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('paper_analysis_evidences');
    }
};
