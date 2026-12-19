<?php

namespace App\Console\Commands;

use App\Models\EfbxDeviceCode;
use App\Models\User;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class CleanupEfbxTokens extends Command
{
    protected $signature = 'cleanup:efbx-tokens';

    protected $description = 'Delete expired efbX device codes and tokens nobody has used for a while';

    public function handle(): int
    {
        $codes = EfbxDeviceCode::where('expires_at', '<=', now())->delete();

        $idleSince = now()->subDays(User::TOKEN_IDLE_DAYS);
        $tokens = PersonalAccessToken::whereRaw('COALESCE(last_used_at, created_at) <= ?', [$idleSince])->delete();

        $this->info("Deleted {$codes} device codes and {$tokens} tokens.");

        return Command::SUCCESS;
    }
}
