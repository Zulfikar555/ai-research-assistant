<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('chat_id', 30)->index();
            $table->enum('direction', ['in', 'out']);
            $table->string('command', 50)->nullable();
            // Text is truncated to 1000 chars by the logger — the audit
            // trail never keeps a full long message.
            $table->text('text')->nullable();
            $table->bigInteger('telegram_message_id')->nullable();
            $table->enum('status', ['received', 'sent', 'failed', 'skipped', 'refused']);
            $table->string('error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_messages');
    }
};
