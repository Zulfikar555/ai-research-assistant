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

    /** Where the credential lives: the Muse vault (local only) or the user's own in-app OAuth tokens. */
    public const SOURCES = ['vault', 'oauth'];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'source',
        'status',
        'profile_name',
        'profile_email',
        'mendeley_user_id',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'auto_sync',
        'library_count',
        'connected_at',
        'last_sync_at',
        'last_error',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'auto_sync' => 'boolean',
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

    public function isOAuth(): bool
    {
        return $this->source === 'oauth';
    }

    /** True when this connection holds OAuth tokens (even if expired — refresh may still work). */
    public function hasOAuthTokens(): bool
    {
        return $this->source === 'oauth'
            && $this->access_token !== null
            && $this->refresh_token !== null;
    }
}
