<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MendeleySyncLog extends Model
{
    /** @use HasFactory<\Database\Factories\MendeleySyncLogFactory> */
    use HasFactory;

    public const DIRECTIONS = ['import', 'export'];

    public const STATUSES = ['running', 'done', 'failed', 'partial'];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'project_id',
        'saved_paper_id',
        'direction',
        'status',
        'imported_count',
        'skipped_count',
        'failed_count',
        'message',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(ResearchProject::class);
    }

    public function savedPaper(): BelongsTo
    {
        return $this->belongsTo(SavedPaper::class);
    }
}
