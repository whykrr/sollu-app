<?php

namespace App\Jobs\ImportExport;

use App\Models\User;
use App\Notifications\ExcelImportCompleted;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;
use Throwable;

abstract class AbstractExcelImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    protected string $userId;

    public ?User $user = null;

    protected $filePath;

    public function __construct(User $user, string $filePath)
    {
        $this->user = $user;
        $this->userId = $user->id;
        $this->filePath = $filePath; // Path in 'local' disk
        $this->onQueue('imports');
    }

    /**
     * Hook executed once before reading Excel chunks (ideal for in-memory preloading).
     */
    protected function beforeImport(): void {}

    /**
     * Get the name of the module for the notification.
     */
    abstract public function getModuleName(): string;

    /**
     * Process a single row from the Excel.
     * Throw an exception if validation or processing fails.
     */
    abstract public function processRow(array $row): void;

    public function handle(): void
    {
        DB::disableQueryLog();

        if (! $this->user) {
            $this->user = User::find($this->userId);
        }

        if (! $this->user) {
            return;
        }

        if (! Storage::disk('local')->exists($this->filePath)) {
            $this->notifyFatalFailure('File impor tidak ditemukan di penyimpanan.');

            return;
        }

        $this->beforeImport();

        // Configure heading row formatter to 'none' so column names stay untouched
        config(['excel.imports.heading_row.formatter' => 'none']);
        HeadingRowFormatter::reset();

        $job = $this;

        $importClass = new class($job) implements ToCollection, WithChunkReading, WithHeadingRow
        {
            private $job;

            public $successCount = 0;

            public $failedRows = [];

            public function __construct($job)
            {
                $this->job = $job;
            }

            public function chunkSize(): int
            {
                return 250;
            }

            public function collection(Collection $rows)
            {
                foreach ($rows as $row) {
                    $rowData = $row->toArray();

                    // Skip completely empty rows
                    if (empty(array_filter($rowData, fn ($val) => $val !== null && $val !== ''))) {
                        continue;
                    }

                    // Trim keys and string values
                    $cleanRowData = [];
                    foreach ($rowData as $k => $v) {
                        $cleanKey = is_string($k) ? trim($k) : $k;
                        $cleanVal = is_string($v) ? trim($v) : $v;
                        $cleanRowData[$cleanKey] = $cleanVal;
                    }

                    try {
                        $this->job->processRow($cleanRowData);
                        $this->successCount++;
                    } catch (Throwable $e) {
                        $cleanRowData['Error Message'] = $e->getMessage();
                        $this->failedRows[] = $cleanRowData;
                    }
                }

                gc_collect_cycles();
            }
        };

        // Execute import from local disk path and ensure local file cleanup
        try {
            Excel::import($importClass, Storage::disk('local')->path($this->filePath));
        } finally {
            Storage::disk('local')->delete($this->filePath);
        }

        $failedUrl = null;
        $failedCount = count($importClass->failedRows);

        // If there are failures, generate a failed rows Excel
        if ($failedCount > 0) {
            Storage::disk('public')->makeDirectory('exports');
            $failedFileName = 'failed_import_'.time().'.xlsx';
            $failedFilePath = 'exports/'.$failedFileName; // Public directory

            $exportFailed = new class($importClass->failedRows) implements FromArray
            {
                private $data;

                public function __construct(array $data)
                {
                    $this->data = $data;
                }

                public function array(): array
                {
                    if (empty($this->data)) {
                        return [];
                    }
                    $headers = array_keys($this->data[0]);

                    return array_merge([$headers], $this->data);
                }
            };

            Excel::store($exportFailed, $failedFilePath, 'public', \Maatwebsite\Excel\Excel::XLSX);
            $failedUrl = route('exports.download', ['file' => $failedFileName]);
        }

        // Notify user
        $expiresAt = $failedCount > 0 ? now()->addDays(1) : null;
        $this->user->notify(new ExcelImportCompleted(
            $this->getModuleName(),
            $importClass->successCount,
            $failedCount,
            $failedUrl,
            $expiresAt
        ));
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Excel import job failed', [
            'job' => static::class,
            'user_id' => $this->userId,
            'file_path' => $this->filePath,
            'error' => $exception->getMessage(),
        ]);

        if (is_string($this->filePath) && $this->filePath !== '' && Storage::disk('local')->exists($this->filePath)) {
            Storage::disk('local')->delete($this->filePath);
        }

        $this->notifyFatalFailure($exception->getMessage());
    }

    protected function notifyFatalFailure(string $errorMessage): void
    {
        $user = $this->user ?? User::find($this->userId);

        if (! $user) {
            return;
        }

        $user->notify(new ExcelImportCompleted(
            moduleName: $this->getModuleName(),
            successCount: 0,
            failedCount: 0,
            errorMessage: $errorMessage,
        ));
    }
}
