<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tiny key/value store for the Telegram poller (updates offset, last
 * poll time, last error). One row per key; no factory — rows are created
 * on demand by BotSetting::get/set.
 */
class BotSetting extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        $row = self::find($key);

        return $row !== null ? $row->value : $default;
    }

    public static function set(string $key, string $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
