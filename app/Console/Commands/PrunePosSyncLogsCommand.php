<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Pos\PosSyncIdempotencyKey;
use App\Models\Pos\PosSyncLog;
use Illuminate\Console\Command;

class PrunePosSyncLogsCommand extends Command
{
    protected $signature = 'pos:prune-sync-logs {--days=30 : Retain sync logs for N days} {--idempotency-days=90 : Retain idempotency keys for N days}';

    protected $description = 'Prune old POS V2 sync logs and expired idempotency keys';

    public function handle(): int
    {
        $logDays = max(1, (int) $this->option('days'));
        $idemDays = max(7, (int) $this->option('idempotency-days'));

        $deletedLogs = PosSyncLog::where('created_at', '<', now()->subDays($logDays))->delete();
        $deletedIdem = PosSyncIdempotencyKey::where('created_at', '<', now()->subDays($idemDays))->delete();

        $this->info("Pruned {$deletedLogs} pos_sync_logs (> {$logDays}d) and {$deletedIdem} pos_sync_idempotency_keys (> {$idemDays}d).");

        return self::SUCCESS;
    }
}
