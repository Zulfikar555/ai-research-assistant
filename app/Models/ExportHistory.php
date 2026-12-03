<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExportHistory extends Model
{
    /** @use HasFactory<\Database\Factories\ExportHistoryFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'project_id',
        'format',
        'paper_count',
        'exported_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'paper_count' => 'integer',
            'exported_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(ResearchProject::class, 'project_id');
    }
}
