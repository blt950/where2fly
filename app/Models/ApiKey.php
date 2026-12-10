<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ApiKey extends Model
{
    use HasFactory;

    public $table = 'api_keys';

    public $timestamps = false;

    public $fillable = [
        'key', 'name', 'ip_address', 'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'disabled' => 'boolean',
        ];
    }

    /** Keys shared by every install of a client app (efbx-…) — one cap would throttle all its users at once */
    public const UNTHROTTLED_PREFIX = 'efbx-';

    public static function isUnthrottledKey(string $key): bool
    {
        return str_starts_with($key, self::UNTHROTTLED_PREFIX);
    }

    public function logs()
    {
        return $this->hasMany(ApiLog::class);
    }
}
