<?php

declare(strict_types=1);

namespace App\Jobs\Inventory;

use App\Enums\OpeningBalanceMode;
use App\Exports\Master\AutoSizedArraySheet;
use App\Models\User;
use App\Notifications\ExcelImportCompleted;
use App\Services\App\Inventory\StockOpeningBalanceImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class ImportStockOpeningBalanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    protected string $userId;

    public function __construct(
        public ?User $user,
        public string $filePath,
        public string $outletId,
        public string $modeValue,
        public bool $saveAsDraft = true,
        public ?string $effectiveDate = null,
        public ?string $notes = null,
    ) {
        $this->userId = (string) $user->id;
        $this->onQueue('imports');
    }

    public function handle(StockOpeningBalanceImportService $importService): void
    {
        DB::disableQueryLog();

        $user = $this->user ?? User::find($this->userId);
        if (! $user) {
            return;
        }

        if (! Storage::disk('local')->exists($this->filePath)) {
            $this->notifyFatalFailure($user, 'File impor tidak ditemukan di penyimpanan.');

            return;
        }

        try {
            $result = $importService->importFromPath(
                fullPath: Storage::disk('local')->path($this->filePath),
                outletId: $this->outletId,
                mode: OpeningBalanceMode::from($this->modeValue),
                user: $user,
                saveAsDraft: $this->saveAsDraft,
                effectiveDate: $this->effectiveDate,
                notes: $this->notes,
            );
        } finally {
            Storage::disk('local')->delete($this->filePath);
        }

        $doc = $result['document'];
        $successCount = $result['success_count'];
        $failedRows = $result['failed_rows'];
        $failedCount = count($failedRows);

        $actionUrl = null;
        $actionText = null;
        $expiresAt = null;

        if ($failedCount > 0) {
            Storage::disk('public')->makeDirectory('exports');
            $failedFileName = 'failed_import_opening_balance_'.time().'.xlsx';
            $failedFilePath = 'exports/'.$failedFileName;

            $exportFailed = new AutoSizedArraySheet(
                rows: $failedRows,
                sheetTitle: 'Data Gagal Impor',
                headings: array_keys($failedRows[0]),
            );

            Excel::store($exportFailed, $failedFilePath, 'public', \Maatwebsite\Excel\Excel::XLSX);
            $actionUrl = route('exports.download', ['file' => $failedFileName]);
            $actionText = 'Unduh Data Gagal';
            $expiresAt = now()->addDays(1);
        } elseif ($doc !== null) {
            $actionUrl = route('inventory.opening-balances.index', ['open' => $doc->id]);
            $actionText = 'Lihat Dokumen';
        }

        $moduleLabel = $doc !== null
            ? "Saldo Awal ({$doc->document_number})"
            : 'Saldo Awal & Migrasi';

        $user->notify(new ExcelImportCompleted(
            moduleName: $moduleLabel,
            successCount: $successCount,
            failedCount: $failedCount,
            failedDownloadUrl: $actionUrl,
            expiresAt: $expiresAt,
            actionText: $actionText,
        ));
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Opening balance Excel import job failed', [
            'job' => static::class,
            'user_id' => $this->userId,
            'outlet_id' => $this->outletId,
            'file_path' => $this->filePath,
            'error' => $exception->getMessage(),
        ]);

        if ($this->filePath !== '' && Storage::disk('local')->exists($this->filePath)) {
            Storage::disk('local')->delete($this->filePath);
        }

        $user = $this->user ?? User::find($this->userId);
        if ($user) {
            $this->notifyFatalFailure($user, $exception->getMessage());
        }
    }

    protected function notifyFatalFailure(User $user, string $errorMessage): void
    {
        $user->notify(new ExcelImportCompleted(
            moduleName: 'Saldo Awal & Migrasi',
            successCount: 0,
            failedCount: 0,
            errorMessage: $errorMessage,
        ));
    }
}
