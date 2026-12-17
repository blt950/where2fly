<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A sign-in waiting for approval (OAuth's device flow, RFC 8628): the efbX app shows the user code,
 * and polls with the device code until someone enters the user code at /connect.
 */
class EfbxDeviceCode extends Model
{
    public const LIFETIME_MINUTES = 10;

    /** Seconds the app waits between polls */
    public const POLL_INTERVAL = 5;

    // No vowels (no words) and nothing that looks alike, as the RFC suggests
    private const ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    protected $fillable = ['device_code', 'user_code', 'device', 'user_id', 'last_polled_at', 'expires_at'];

    protected function casts(): array
    {
        return ['last_polled_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /**
     * @return array{0: self, 1: string} The row, and the device code only the app may know
     */
    public static function issue(string $device): array
    {
        $secret = Str::random(64);

        do {
            $userCode = collect(range(1, 8))->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])->implode('');
        } while (self::where('user_code', $userCode)->exists());

        $code = self::create([
            'device_code' => hash('sha256', $secret),
            'user_code' => $userCode,
            'device' => $device,
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES),
        ]);

        return [$code, $secret];
    }

    /**
     * The code someone typed, whatever its case, spaces and dashes, if it still waits for approval
     */
    public static function awaiting(?string $typed): ?self
    {
        $userCode = preg_replace('/[^A-Z]/', '', strtoupper((string) $typed));

        return self::active()->whereNull('user_id')->where('user_code', $userCode)->first();
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    /**
     * As shown: BCDF-GHJK
     */
    public function formatted(): string
    {
        return implode('-', str_split($this->user_code, 4));
    }
}
