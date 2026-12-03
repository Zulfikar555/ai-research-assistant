<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_chats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Telegram chat id as a string: ids are 64-bit and group ids
            // are negative — a string column avoids any overflow.
            $table->string('chat_id', 30)->unique();
            $table->string('chat_type', 20)->default('private');
            $table->string('first_name', 255)->nullable();
            $table->string('username', 255)->nullable();
            $table->timestamp('bound_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_chats');
    }
};
