<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaperFullText extends Model
{
    /** @use HasFactory<\Database\Factories\PaperFullTextFactory> */
    use HasFactory;

    public const STATUSES = ['pending', 'running', 'ready', 'failed', 'unavailable'];

    public const SOURCES = ['provider', 'unpaywall'];

    /** Minimum extracted characters for the text to count as usable. */
    public static function minChars(): int
    {
        return max(100, (int) config('ai.full_text.min_text_chars', 1000));
    }

    /** @var list<string> */
    protected $fillable = [
        'paper_id',
        'source',
        'source_url',
        'status',
        'text',
        'text_chars',
        'error_message',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'text_chars' => 'integer',
        ];
    }

    public function paper(): BelongsTo
    {
        return $this->belongsTo(Paper::class);
    }

    /** Usable for full-text analysis: extracted text is present and long enough. */
    public function isReady(): bool
    {
        return $this->status === 'ready'
            && is_string($this->text) && trim($this->text) !== ''
            && $this->text_chars >= static::minChars();
    }
}
