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
        Schema::table('saved_papers', function (Blueprint $table) {
            // Mendeley document id created by "Save to Mendeley".
            // Idempotency: a row with this filled is already saved; the
            // same paper in another project reuses the id instead of
            // creating a duplicate document in Mendeley.
            $table->string('mendeley_document_id', 100)->nullable()->after('notes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('saved_papers', function (Blueprint $table) {
            $table->dropColumn('mendeley_document_id');
        });
    }
};
