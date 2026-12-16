<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Draft\DocumentDraft;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class PruneExpiredDraftsCommand extends Command
{
    protected $signature = 'drafts:prune
                            {--days=90 : Retention days for inactive drafts}
                            {--dry-run : Simulate pruning without deleting}';

    protected $description = 'Permanently delete expired or inactive document drafts from Pusat Draf';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $isDryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();
        $cutoff = $now->copy()->subDays($days);

        $query = DocumentDraft::withTrashed()
            ->where(function ($sub) use ($now, $cutoff) {
                $sub->where('expires_at', '<=', $now)
                    ->orWhere('last_edited_at', '<=', $cutoff);
            });

        $totalMatching = (clone $query)->count();

        $this->info('Draft pruning criteria:');
        $this->line("- Expired before: {$now->toDateTimeString()}");
        $this->line("- Last edited before: {$cutoff->toDateTimeString()} ({$days} days)");

        if ($isDryRun) {
            $this->warn("[DRY RUN] Would permanently delete {$totalMatching} draft records.");

            return self::SUCCESS;
        }

        if ($totalMatching === 0) {
            $this->info('No expired drafts matched pruning criteria.');

            return self::SUCCESS;
        }

        $deletedCount = 0;
        $chunkSize = 500;

        do {
            $ids = (clone $query)
                ->limit($chunkSize)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $affected = DocumentDraft::withTrashed()
                ->whereIn('id', $ids)
                ->forceDelete();

            $deletedCount += $affected;
            $this->line("Deleted batch: {$affected} drafts (Total: {$deletedCount}/{$totalMatching})");
        } while ($ids->count() === $chunkSize);

        $this->info("Successfully pruned {$deletedCount} expired draft records.");
        Log::info("Document draft prune completed: {$deletedCount} records deleted.");

        return self::SUCCESS;
    }
}
