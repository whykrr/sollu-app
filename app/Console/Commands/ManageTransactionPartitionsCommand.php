<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ManageTransactionPartitionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'transactions:manage-partitions {--months-ahead=3 : Jumlah bulan ke depan untuk pre-create partisi}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Pre-create monthly range partitions for transactions and transaction_items tables';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $monthsAhead = (int) $this->option('months-ahead');
        $driver = DB::getDriverName();

        $this->info("Menjalankan manajemen partisi transaksi (Pre-create: {$monthsAhead} bulan ke depan, Driver: {$driver})...");

        if ($driver === 'pgsql') {
            $this->managePostgreSqlPartitions($monthsAhead);
        } else {
            $this->line('  ℹ SQLite tidak mendukung declarative partitioning. Dilewati.');
        }

        $this->info('Manajemen partisi transaksi selesai.');

        return self::SUCCESS;
    }

    /**
     * Buat partisi native PostgreSQL untuk transactions dan transaction_items.
     */
    protected function managePostgreSqlPartitions(int $monthsAhead): void
    {
        $now = Carbon::now()->startOfMonth();

        for ($i = 0; $i <= $monthsAhead; $i++) {
            $targetMonth = $now->copy()->addMonths($i);
            $suffix = $targetMonth->format('Y_m');
            $from = $targetMonth->copy()->startOfMonth()->toDateTimeString();
            $to = $targetMonth->copy()->addMonth()->startOfMonth()->toDateTimeString();

            $txPartition = "transactions_{$suffix}";
            $txiPartition = "transaction_items_{$suffix}";

            DB::statement("
                CREATE TABLE IF NOT EXISTS {$txPartition}
                PARTITION OF transactions
                FOR VALUES FROM ('{$from}') TO ('{$to}');
            ");

            DB::statement("
                CREATE TABLE IF NOT EXISTS {$txiPartition}
                PARTITION OF transaction_items
                FOR VALUES FROM ('{$from}') TO ('{$to}');
            ");

            $this->line("  ✓ Partisi {$txPartition} & {$txiPartition} siap ({$targetMonth->format('M Y')}).");
        }
    }
}
