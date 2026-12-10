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

    /** Keys shared by every install of a client app: unthrottled, as one cap would hit all its users at once */
    public const EFBX_PREFIX = 'efbx-';

    public static function isEfbxKey(string $key): bool
    {
        return str_starts_with($key, self::EFBX_PREFIX);
    }

    public function logs()
    {
        return $this->hasMany(ApiLog::class);
    }
}
