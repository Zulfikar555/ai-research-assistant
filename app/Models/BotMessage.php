<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BotMessage extends Model
{
    /** @use HasFactory<\Database\Factories\BotMessageFactory> */
    use HasFactory;

    public const DIRECTIONS = ['in', 'out'];

    public const STATUSES = ['received', 'sent', 'failed', 'skipped', 'refused'];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'chat_id',
        'direction',
        'command',
        'text',
        'telegram_message_id',
        'status',
        'error',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'telegram_message_id' => 'integer',
        ];
    }
}
