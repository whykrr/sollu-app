<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Audit\ActivityLog;
use App\Models\Business;
use App\Models\Inventory\InventoryMovement;
use App\Models\Outlet;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionInvoice;
use App\Services\App\Inventory\InventoryLedgerReplayService;
use App\Services\App\Inventory\StockAvailabilityService;
use App\Services\App\Reports\DashboardService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurgeSalesTransactionCommand extends Command
{
    protected $signature = 'sales:purge-transaction
        {identifier : Nomor faktur (invoice_number), nomor transaksi (transaction_number), atau UUID transaksi}
        {--business= : Filter/validasi UUID bisnis}
        {--force : Eksekusi penghapusan permanen (tanpa flag ini otomatis berjalan dalam mode dry-run)}
        {--keep-audit : Pertahankan entri audit log terkait}';

    protected $description = 'Hapus permanen transaksi penjualan/faktur beserta retur, kas retur, mutasi stok, dan rekonsiliasi saldo Moving Average.';

    public function __construct(
        protected readonly StockAvailabilityService $stockAvailabilityService,
        protected readonly InventoryLedgerReplayService $ledgerReplayService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $identifier = trim((string) $this->argument('identifier'));
        $businessOption = $this->option('business');
        $businessId = is_string($businessOption) && trim($businessOption) !== ''
            ? trim($businessOption)
            : null;
        $force = (bool) $this->option('force');
        $keepAudit = (bool) $this->option('keep-audit');

        if ($identifier === '') {
            $this->error('Identifier transaksi/faktur tidak boleh kosong.');

            return self::INVALID;
        }

        $resolution = $this->resolveTransaction($identifier, $businessId);
        if ($resolution['status'] === 'ambiguous') {
            $this->error("Identifier '{$identifier}' ditemukan pada lebih dari satu bisnis. Gunakan opsi --business=<uuid>:");
            foreach ($resolution['matches'] as $match) {
                $this->line("  - Business ID: {$match->business_id} | Trx: {$match->transaction_number} | ID: {$match->id}");
            }

            return self::FAILURE;
        }

        if ($resolution['status'] === 'not_found' || ! $resolution['transaction'] instanceof Transaction) {
            $this->error("Transaksi atau faktur dengan identifier '{$identifier}' tidak ditemukan.");

            return self::FAILURE;
        }

        $tx = $resolution['transaction'];
        $scope = $this->collectScopeData($tx);
        $this->renderSummary($tx, $scope, ! $force);

        if (! $force) {
            $this->warn('Mode DRY-RUN aktif. Tidak ada data yang diubah. Jalankan ulang dengan --force untuk mengeksekusi.');

            return self::SUCCESS;
        }

        if ($this->input->isInteractive() && ! $this->confirm('Yakin ingin menghapus permanen seluruh data di atas?', false)) {
            $this->info('Operasi dibatalkan.');

            return self::SUCCESS;
        }

        $this->executePurge($tx, $scope, $keepAudit);
        $this->info('Selesai. Data transaksi, retur, mutasi stok, saldo stok, dan cache dashboard telah dibersihkan.');

        return self::SUCCESS;
    }

    /**
     * Resolve a unique Transaction by invoice_number, transaction_number, or UUID.
     *
     * @return array{status: 'found'|'not_found'|'ambiguous', transaction: ?Transaction, matches: Collection<int, Transaction>}
     */
    private function resolveTransaction(string $identifier, ?string $businessId): array
    {
        $txIdsFromInvoice = TransactionInvoice::query()
            ->where('invoice_number', $identifier)
            ->pluck('transaction_id')
            ->all();

        $matches = Transaction::query()
            ->with(['outlet.business', 'invoice'])
            ->when($businessId !== null, fn (Builder $q) => $q->where('business_id', $businessId))
            ->where(function (Builder $q) use ($identifier, $txIdsFromInvoice): void {
                $q->where('transaction_number', $identifier);

                if ($txIdsFromInvoice !== []) {
                    $q->orWhereIn('id', $txIdsFromInvoice);
                }

                if (Str::isUuid($identifier)) {
                    $q->orWhere('id', $identifier);
                }
            })
            ->get();

        if ($matches->isEmpty()) {
            return ['status' => 'not_found', 'transaction' => null, 'matches' => $matches];
        }

        if ($matches->count() > 1) {
            return ['status' => 'ambiguous', 'transaction' => null, 'matches' => $matches];
        }

        return ['status' => 'found', 'transaction' => $matches->first(), 'matches' => $matches];
    }

    /**
     * Collect all dependent records that will be purged or replayed.
     *
     * @return array<string, mixed>
     */
    private function collectScopeData(Transaction $tx): array
    {
        $txDateRaw = $this->rawDateTime($tx->getRawOriginal('transaction_date'), $tx->transaction_date);

        $returns = SalesReturn::query()
            ->where('business_id', $tx->business_id)
            ->where('transaction_id', $tx->id)
            ->get();

        $returnIds = $returns->pluck('id')->all();
        $cashTxIds = $returns->pluck('cash_transaction_id')->filter()->values()->all();

        $movements = InventoryMovement::query()
            ->where('business_id', $tx->business_id)
            ->where(function (Builder $q) use ($tx, $returnIds): void {
                $q->where(function (Builder $sub) use ($tx): void {
                    $sub->where('reference_type', Transaction::class)
                        ->where('reference_id', $tx->id);
                });

                if ($returnIds !== []) {
                    $q->orWhere(function (Builder $sub) use ($returnIds): void {
                        $sub->where('reference_type', SalesReturn::class)
                            ->whereIn('reference_id', $returnIds);
                    });
                }
            })
            ->orderBy('effective_at')
            ->get();

        $affectedItemIds = $movements->pluck('inventory_item_id')->unique()->values()->all();
        $earliestRaw = $movements->isNotEmpty()
            ? $movements->min(fn (InventoryMovement $m) => $this->rawDateTime($m->getRawOriginal('effective_at'), $m->effective_at))
            : null;

        $subsequentMovementsCount = 0;
        if ($affectedItemIds !== [] && $earliestRaw !== null) {
            $subsequentMovementsCount = InventoryMovement::query()
                ->where('business_id', $tx->business_id)
                ->where('outlet_id', $tx->outlet_id)
                ->whereIn('inventory_item_id', $affectedItemIds)
                ->where('effective_at', '>=', $earliestRaw)
                ->whereNotIn('id', $movements->pluck('id')->all())
                ->count();
        }

        return [
            'tx_date_raw' => $txDateRaw,
            'returns' => $returns,
            'return_ids' => $returnIds,
            'cash_tx_ids' => $cashTxIds,
            'movements' => $movements,
            'affected_item_ids' => $affectedItemIds,
            'earliest_effective_raw' => $earliestRaw,
            'subsequent_movements_count' => $subsequentMovementsCount,
            'items_count' => DB::table('transaction_items')
                ->where('transaction_id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->count(),
            'payments_count' => DB::table('transaction_payments')
                ->where('transaction_id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->count(),
            'promos_count' => DB::table('transaction_promos')
                ->where('transaction_id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->count(),
            'audit_count' => $this->buildAuditLogQuery($tx, $returnIds)->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    private function renderSummary(Transaction $tx, array $scope, bool $isDryRun): void
    {
        $modeLabel = $isDryRun ? 'DRY-RUN (Preview)' : 'EXECUTE PURGE';

        $this->info("=== {$modeLabel} ===");
        $this->line('Bisnis              : '.($tx->outlet?->business?->name ?? '-')." ({$tx->business_id})");
        $this->line('Outlet              : '.($tx->outlet?->name ?? '-')." ({$tx->outlet_id})");
        $this->line("Transaction ID      : {$tx->id}");
        $this->line("Transaction Number  : {$tx->transaction_number}");
        $this->line('Invoice Number      : '.($tx->invoice?->invoice_number ?? '-'));
        $this->line("Transaction Date    : {$scope['tx_date_raw']}");
        $this->line('Status              : '.($tx->status?->value ?? (string) $tx->status));
        $this->line('Total               : '.number_format((float) $tx->total, 2, ',', '.'));
        $this->line("Transaction Items   : {$scope['items_count']}");
        $this->line("Payments / Promos   : {$scope['payments_count']} / {$scope['promos_count']}");
        $this->line('Sales Returns       : '.$scope['returns']->count());

        foreach ($scope['returns'] as $return) {
            $status = $return->status?->value ?? (string) $return->status;
            $this->line("  - {$return->return_number} [{$status}] (ID: {$return->id})");
        }

        $this->line('Cash Transactions   : '.count($scope['cash_tx_ids']));
        $this->line('Inventory Movements : '.$scope['movements']->count().' ('.count($scope['affected_item_ids']).' item terdampak)');
        $this->line("Audit Logs          : {$scope['audit_count']}");

        if ($scope['subsequent_movements_count'] > 0) {
            $this->warn("Terdapat {$scope['subsequent_movements_count']} mutasi stok lanjutan pada item terdampak; saldo dan ledger akan di-replay ulang.");
        }
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    private function executePurge(Transaction $tx, array $scope, bool $keepAudit): void
    {
        DB::transaction(function () use ($tx, $scope, $keepAudit): void {
            /** @var Collection<int, InventoryMovement> $movements */
            $movements = $scope['movements'];
            /** @var array<int, string> $itemIds */
            $itemIds = $scope['affected_item_ids'];
            $earliestRaw = $scope['earliest_effective_raw'];

            if ($movements->isNotEmpty() && $earliestRaw !== null) {
                $outlet = $tx->outlet ?? Outlet::find($tx->outlet_id);
                $business = $outlet?->business ?? Business::find($tx->business_id);
                $earliestAt = Carbon::parse((string) $earliestRaw);

                $lockedBalances = $outlet
                    ? $this->stockAvailabilityService->lockBalances($outlet, $itemIds)
                    : collect();

                $anchorStates = $this->ledgerReplayService->getStatesAt(
                    businessId: (string) $tx->business_id,
                    outletId: (string) $tx->outlet_id,
                    inventoryItemIds: $itemIds,
                    effectiveAt: $earliestAt,
                    preloadedBalances: $lockedBalances,
                    inclusive: false,
                );

                DB::table('inventory_movements')
                    ->whereIn('id', $movements->pluck('id')->all())
                    ->delete();

                if ($business instanceof Business && $outlet instanceof Outlet) {
                    $this->ledgerReplayService->replayManyFrom(
                        business: $business,
                        outlet: $outlet,
                        inventoryItemIds: $itemIds,
                        fromEffectiveAt: $earliestAt,
                        lockedBalances: $lockedBalances,
                        precomputedAnchorStates: $anchorStates,
                    );
                } else {
                    $this->warn('Business/Outlet tidak ditemukan untuk replay saldo stok; hanya mutasi yang dihapus.');
                }
            }

            if ($scope['return_ids'] !== []) {
                DB::table('sales_return_items')
                    ->whereIn('sales_return_id', $scope['return_ids'])
                    ->delete();
                DB::table('sales_returns')
                    ->whereIn('id', $scope['return_ids'])
                    ->delete();
            }

            if ($scope['cash_tx_ids'] !== []) {
                DB::table('cash_transactions')
                    ->whereIn('id', $scope['cash_tx_ids'])
                    ->delete();
            }

            $txDateRaw = (string) $scope['tx_date_raw'];
            DB::table('transaction_invoices')
                ->where('transaction_id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->delete();
            DB::table('transaction_payments')
                ->where('transaction_id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->delete();
            DB::table('transaction_promos')
                ->where('transaction_id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->delete();
            DB::table('transaction_items')
                ->where('transaction_id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->delete();
            DB::table('transactions')
                ->where('id', $tx->id)
                ->where('transaction_date', $txDateRaw)
                ->delete();

            if (! $keepAudit) {
                $this->buildAuditLogQuery($tx, $scope['return_ids'])->delete();
            }

            DashboardService::invalidateForBusiness((string) $tx->business_id);
        });
    }

    /**
     * @param  array<int, string>  $returnIds
     * @return Builder<ActivityLog>
     */
    private function buildAuditLogQuery(Transaction $tx, array $returnIds): Builder
    {
        return ActivityLog::query()
            ->where('business_id', $tx->business_id)
            ->where(function (Builder $q) use ($tx, $returnIds): void {
                $q->where(function (Builder $sub) use ($tx): void {
                    $sub->where('subject_type', Transaction::class)
                        ->where('subject_id', $tx->id);
                });

                if ($returnIds !== []) {
                    $q->orWhere(function (Builder $sub) use ($returnIds): void {
                        $sub->where('subject_type', SalesReturn::class)
                            ->whereIn('subject_id', $returnIds);
                    });
                }
            });
    }

    private function rawDateTime(mixed $raw, mixed $casted): string
    {
        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        if ($casted instanceof \DateTimeInterface) {
            return Carbon::instance($casted)->toDateTimeString();
        }

        return (string) $casted;
    }
}
