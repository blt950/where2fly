<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class ApiLog extends Model
{
    use HasFactory, MassPrunable;

    public const RETENTION_DAYS = 90;

    public $timestamps = false;

    public $fillable = ['api_key_id', 'endpoint', 'client', 'metadata', 'time'];

    public function key()
    {
        return $this->belongsTo(ApiKey::class);
    }

    public function prunable(): Builder
    {
        return static::where('time', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
