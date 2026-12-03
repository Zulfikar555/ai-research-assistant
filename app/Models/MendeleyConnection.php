<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MendeleyConnection extends Model
{
    /** @use HasFactory<\Database\Factories\MendeleyConnectionFactory> */
    use HasFactory;

    public const STATUSES = ['connected', 'disconnected', 'unavailable'];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'status',
        'profile_name',
        'profile_email',
        'mendeley_user_id',
        'library_count',
        'connected_at',
        'last_sync_at',
        'last_error',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'connected_at' => 'datetime',
            'last_sync_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected';
    }
}
