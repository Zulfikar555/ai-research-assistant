<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Automatic Open Access PDF upload to Mendeley (Fase 11): track the
     * per-saved-paper PDF state next to the metadata document id.
     *
     * - pdf_status: null = never attempted (incl. all legacy rows);
     *   pending = download/upload in flight; uploaded = file attached;
     *   unavailable = no legal OA PDF; failed = upload failed (the
     *   message lives in the latest pdf_upload sync log).
     * - mendeley_file_id: the file id returned by POST /files (201).
     *   Set only when uploaded. This column IS the local dedupe flag.
     * - pdf_filehash: the filehash returned by POST /files, stored as
     *   returned by Mendeley for reference. NOTE (probe 2026-12-03):
     *   Mendeley's filehash is deterministic per content but is NOT
     *   the SHA1 of the stored bytes — a byte-identical download-back
     *   has a different SHA1 — so it must never be used as an
     *   integrity gate; the size check is the integrity signal.
     */
    public function up(): void
    {
        Schema::table('saved_papers', function (Blueprint $table) {
            $table->string('pdf_status', 20)->nullable()->after('mendeley_document_id');
            $table->string('mendeley_file_id', 100)->nullable()->after('pdf_status');
            $table->string('pdf_filehash', 64)->nullable()->after('mendeley_file_id');
        });
    }

    public function down(): void
    {
        Schema::table('saved_papers', function (Blueprint $table) {
            $table->dropColumn(['pdf_status', 'mendeley_file_id', 'pdf_filehash']);
        });
    }
};
