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
        Schema::create('mendeley_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // connected = vault credential works; disconnected = local disable
            // (never revokes the vault credential); unavailable = last live
            // check failed (401/403/unreachable).
            $table->string('status', 20)->default('disconnected');
            $table->string('profile_name', 255)->nullable();
            $table->string('profile_email', 255)->nullable();
            $table->string('mendeley_user_id', 100)->nullable();
            $table->unsignedInteger('library_count')->default(0);
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mendeley_connections');
    }
};
