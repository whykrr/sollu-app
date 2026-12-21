<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\UserRememberToken;
use Illuminate\Console\Command;

class PruneRememberTokensCommand extends Command
{
    protected $signature = 'auth:prune-remember-tokens
        {--expired-days=7 : Hapus token yang kedaluwarsa lebih dari N hari}
        {--revoked-days=30 : Hapus token yang dicabut lebih dari N hari}';

    protected $description = 'Prune expired and long-revoked multi-device remember tokens';

    public function handle(): int
    {
        $expiredDays = max(0, (int) $this->option('expired-days'));
        $revokedDays = max(0, (int) $this->option('revoked-days'));

        $expiredCutoff = now()->subDays($expiredDays);
        $revokedCutoff = now()->subDays($revokedDays);

        $deleted = UserRememberToken::query()
            ->where(function ($query) use ($expiredCutoff, $revokedCutoff): void {
                $query->where('expires_at', '<', $expiredCutoff)
                    ->orWhere('absolute_expires_at', '<', $expiredCutoff)
                    ->orWhere(function ($revokedQuery) use ($revokedCutoff): void {
                        $revokedQuery->whereNotNull('revoked_at')
                            ->where('revoked_at', '<', $revokedCutoff);
                    });
            })
            ->delete();

        $this->info("Pruned {$deleted} stale remember token(s).");

        return self::SUCCESS;
    }
}
