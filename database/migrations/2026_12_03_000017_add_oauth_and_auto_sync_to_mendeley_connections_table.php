<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-user Mendeley OAuth (Fase 10): the mendeley_connections row
     * becomes the per-user token store for the in-app OAuth flow. The
     * vault path (source 'vault') keeps working locally with no tokens
     * in this table; the OAuth path (source 'oauth') stores the user's
     * own access/refresh tokens encrypted (Laravel 'encrypted' cast)
     * plus an auto-sync toggle (default on).
     */
    public function up(): void
    {
        Schema::table('mendeley_connections', function (Blueprint $table) {
            $table->string('source', 20)->default('vault')->after('user_id');
            $table->text('access_token')->nullable()->after('mendeley_user_id');
            $table->text('refresh_token')->nullable()->after('access_token');
            $table->timestamp('token_expires_at')->nullable()->after('refresh_token');
            $table->boolean('auto_sync')->default(true)->after('token_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('mendeley_connections', function (Blueprint $table) {
            $table->dropColumn(['source', 'access_token', 'refresh_token', 'token_expires_at', 'auto_sync']);
        });
    }
};
