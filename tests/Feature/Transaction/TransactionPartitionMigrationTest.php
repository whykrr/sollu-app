<?php

declare(strict_types=1);

namespace Tests\Feature\Transaction;

use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TransactionPartitionMigrationTest extends TestCase
{
    /**
     * Dapatkan koneksi PostgreSQL riil jika tersedia, fallback ke default.
     */
    protected function getPgsqlConnection(): ?Connection
    {
        try {
            if (config('database.connections.pgsql.database') === ':memory:') {
                config(['database.connections.pgsql.database' => 'sollu_core']);
                DB::purge('pgsql');
            }
            $conn = DB::connection('pgsql');
            $conn->getPdo();

            return $conn;
        } catch (\Throwable) {
            return null;
        }
    }

    public function test_migration_creates_partitioned_tables_and_preserves_legacy_data(): void
    {
        $pgsql = $this->getPgsqlConnection();

        if ($pgsql) {
            // Verifikasi tabel transactions & transaction_items berjenis deklaratif partisi (relkind = 'p')
            $relkinds = $pgsql->table('pg_class')
                ->whereIn('relname', ['transactions', 'transaction_items'])
                ->pluck('relkind', 'relname');

            $this->assertSame('p', $relkinds['transactions'] ?? null, 'Tabel transactions harus berupa partitioned table (relkind = p)');
            $this->assertSame('p', $relkinds['transaction_items'] ?? null, 'Tabel transaction_items harus berupa partitioned table (relkind = p)');

            // Verifikasi 54 baris data eksisting termigrasi utuh
            $txCount = $pgsql->table('transactions')->count();
            $this->assertSame(54, $txCount, '54 data transaksi eksisting harus termigrasi utuh tanpa kehilangan');

            $txiCount = $pgsql->table('transaction_items')->count();
            $this->assertSame(136, $txiCount, '136 data transaction_items eksisting harus termigrasi utuh');

            // Verifikasi integritas business_id: tidak ada yang NULL
            $nullBizTx = $pgsql->table('transactions')->whereNull('business_id')->count();
            $this->assertSame(0, $nullBizTx, 'Seluruh record transactions wajib memiliki business_id terisi valid');

            $nullBizTxi = $pgsql->table('transaction_items')->whereNull('business_id')->count();
            $this->assertSame(0, $nullBizTxi, 'Seluruh record transaction_items wajib memiliki business_id terisi valid');

            // Verifikasi normalisasi status: tidak ada lagi status 'paid' atau 'unpaid'
            $invalidStatusCount = $pgsql->table('transactions')
                ->whereIn('status', ['paid', 'unpaid'])
                ->count();
            $this->assertSame(0, $invalidStatusCount, 'Status transactions harus dinormalisasi (tidak boleh ada status paid/unpaid)');
        } else {
            // Fallback SQLite assertions
            $this->assertTrue(Schema::hasTable('transactions'));
            $this->assertTrue(Schema::hasTable('transaction_items'));
        }
    }

    public function test_manage_partitions_command_creates_future_partitions(): void
    {
        $exitCode = Artisan::call('transactions:manage-partitions', ['--months-ahead' => 3]);
        $this->assertSame(0, $exitCode);

        $pgsql = $this->getPgsqlConnection();
        if ($pgsql) {
            // Verifikasi partisi bulan ini & 3 bulan ke depan terdaftar di pg_inherits
            $now = Carbon::now()->startOfMonth();
            for ($i = 0; $i <= 3; $i++) {
                $targetMonth = $now->copy()->addMonths($i);
                $txPartName = 'transactions_'.$targetMonth->format('Y_m');
                $txiPartName = 'transaction_items_'.$targetMonth->format('Y_m');

                $existsTx = $pgsql->select("
                    SELECT 1 FROM pg_inherits i
                    JOIN pg_class c ON c.oid = i.inhrelid
                    JOIN pg_class p ON p.oid = i.inhparent
                    WHERE p.relname = 'transactions' AND c.relname = ?
                ", [$txPartName]);

                $this->assertNotEmpty($existsTx, "Partisi {$txPartName} harus terdaftar di pg_inherits.");

                $existsTxi = $pgsql->select("
                    SELECT 1 FROM pg_inherits i
                    JOIN pg_class c ON c.oid = i.inhrelid
                    JOIN pg_class p ON p.oid = i.inhparent
                    WHERE p.relname = 'transaction_items' AND c.relname = ?
                ", [$txiPartName]);

                $this->assertNotEmpty($existsTxi, "Partisi {$txiPartName} harus terdaftar di pg_inherits.");
            }
        }
    }

    public function test_partition_pruning_on_date_filtered_queries(): void
    {
        $pgsql = $this->getPgsqlConnection();

        if (! $pgsql) {
            $this->markTestSkipped('Partition pruning test requires PostgreSQL connection.');
        }

        // Jalankan EXPLAIN query dengan filter transaction_date untuk memverifikasi partition pruning
        $explain = $pgsql->select("
            EXPLAIN (FORMAT JSON)
            SELECT * FROM transactions
            WHERE transaction_date >= '2026-10-01 00:00:00'
              AND transaction_date < '2026-11-01 00:00:00'
        ");

        $rawJson = $explain[0]->{'QUERY PLAN'} ?? null;
        $this->assertNotNull($rawJson);

        $planStr = is_string($rawJson) ? $rawJson : json_encode($rawJson);

        // Hanya partisi transactions_2026_10 yang boleh discan atau disebut dalam plan
        $this->assertStringContainsString('transactions_2026_10', $planStr);
        $this->assertStringNotContainsString('transactions_2026_01', $planStr);
    }

    public function test_migration_rollback_symmetry(): void
    {
        $pgsql = $this->getPgsqlConnection();
        if (! $pgsql) {
            $this->markTestSkipped('PostgreSQL connection required for rollback symmetry verification.');
        }

        // Uji rollback 2 migrasi terakhir pada PostgreSQL (rebuild_transactions + unify_negative_stock)
        $rollbackExit = Artisan::call('migrate:rollback', ['--step' => 2, '--database' => 'pgsql']);
        $this->assertSame(0, $rollbackExit);

        // Verifikasi bahwa legacy_transactions berhasil dikembalikan menjadi transactions
        $hasTransactions = $pgsql->select("SELECT 1 FROM information_schema.tables WHERE table_name = 'transactions'");
        $this->assertNotEmpty($hasTransactions);

        // Re-run migrate
        $migrateExit = Artisan::call('migrate', ['--database' => 'pgsql']);
        $this->assertSame(0, $migrateExit);

        // Pastikan tabel transactions kembali terpartisi dan 54 baris data tetap utuh
        $relkind = $pgsql->table('pg_class')->where('relname', 'transactions')->value('relkind');
        $this->assertSame('p', $relkind);

        $txCount = $pgsql->table('transactions')->count();
        $this->assertSame(54, $txCount);
    }
}
