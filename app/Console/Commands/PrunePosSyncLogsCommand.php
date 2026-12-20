<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Pos\PosSyncDeadLetter;
use App\Models\Pos\PosSyncIdempotencyKey;
use App\Models\Pos\PosSyncLog;
use Illuminate\Console\Command;

class PrunePosSyncLogsCommand extends Command
{
    protected $signature = 'pos:prune-sync-logs {--days=30 : Retain sync logs for N days} {--idempotency-days=90 : Retain idempotency keys and resolved dead-letters for N days}';

    protected $description = 'Prune old POS V2 sync logs, expired idempotency keys, and resolved dead-letters (never prunes pending DLQ)';

    public function handle(): int
    {
        $logDays = max(1, (int) $this->option('days'));
        $idemDays = max(7, (int) $this->option('idempotency-days'));

        $deletedLogs = PosSyncLog::where('created_at', '<', now()->subDays($logDays))->delete();
        $deletedIdem = PosSyncIdempotencyKey::where('created_at', '<', now()->subDays($idemDays))->delete();
        // Pending dead-letters are NEVER auto-pruned so zero offline data can be silently orphaned.
        $deletedDlq = PosSyncDeadLetter::whereIn('status', [
            PosSyncDeadLetter::STATUS_REPLAYED,
            PosSyncDeadLetter::STATUS_DISMISSED,
        ])
            ->where('resolved_at', '<', now()->subDays($idemDays))
            ->delete();

        $this->info("Pruned {$deletedLogs} pos_sync_logs (> {$logDays}d), {$deletedIdem} pos_sync_idempotency_keys (> {$idemDays}d), and {$deletedDlq} resolved pos_sync_dead_letters (> {$idemDays}d).");

        return self::SUCCESS;
    }
}
