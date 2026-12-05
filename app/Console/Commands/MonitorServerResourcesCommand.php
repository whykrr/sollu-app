<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Monitoring\ServerResourceMonitorService;
use Illuminate\Console\Command;

class MonitorServerResourcesCommand extends Command
{
    protected $signature = 'server:monitor-resources {--dry-run : Tampilkan metrik tanpa mengirim notifikasi Discord}';

    protected $description = 'Monitor penggunaan CPU, RAM, dan Disk VPS secara ringan dan kirim alert Discord saat melewati threshold.';

    public function handle(ServerResourceMonitorService $monitorService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $monitorService->checkAndNotify(dryRun: $dryRun);

        $rows = [];
        foreach ($result['metrics'] as $metric => $data) {
            $rows[] = [
                strtoupper($metric),
                sprintf('%.1f%%', $data['percent']),
                $data['detail'],
            ];
        }

        $this->table(['Resource', 'Usage', 'Detail'], $rows);

        if ($dryRun) {
            $this->info('Dry-run selesai. Tidak ada notifikasi Discord yang dikirim.');
        } else {
            $sentCount = count(array_filter($result['notifications'], fn (array $item): bool => $item['sent']));
            $this->info("Pengecekan selesai. Notifikasi terkirim: {$sentCount}");
        }

        return self::SUCCESS;
    }
}
