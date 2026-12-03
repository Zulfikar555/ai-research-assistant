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
        Schema::create('papers', function (Blueprint $table) {
            $table->id();
            // DOI is the canonical identity; nullable because some records
            // (notably Semantic Scholar rows) have none. MySQL allows
            // several NULLs in a unique index, so no-DOI papers still save.
            $table->string('doi', 255)->nullable()->unique();
            // Normalised title (see PaperNormalizer::titleKey) used to dedupe
            // papers without a DOI, together with the publication year.
            $table->string('title_key', 64)->nullable()->index();
            $table->string('title', 1000);
            $table->json('authors')->nullable();
            $table->smallInteger('year')->nullable();
            $table->string('publisher', 500)->nullable();
            $table->string('source', 500)->nullable();
            $table->text('abstract')->nullable();
            $table->string('pdf_url', 1000)->nullable();
            $table->string('pdf_status', 20)->default('unavailable');
            $table->boolean('open_access')->default(false);
            $table->string('provider', 50)->nullable();
            $table->string('provider_id', 300)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('papers');
    }
};
