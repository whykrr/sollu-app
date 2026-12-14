<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Shared lock-safe sequential document number generator for inventory documents.
 */
class InventoryDocumentNumberService
{
    public function generate(
        string $table,
        string $column,
        string $businessId,
        string $prefix,
        string $dateFormat = 'Ymd',
        int $padLength = 3,
        ?Carbon $timestamp = null,
        ?string $customSeparator = '-',
    ): string {
        $ts = $timestamp ?? now();
        $datePart = $ts->format($dateFormat);
        $fullPrefix = $prefix.$customSeparator.$datePart.$customSeparator;

        $latestNumber = DB::table($table)
            ->where('business_id', $businessId)
            ->where($column, 'like', $fullPrefix.'%')
            ->lockForUpdate()
            ->orderByDesc($column)
            ->value($column);

        $nextSeq = 1;
        if (is_string($latestNumber) && str_starts_with($latestNumber, $fullPrefix)) {
            $suffix = substr($latestNumber, strlen($fullPrefix));
            if (is_numeric($suffix)) {
                $nextSeq = ((int) $suffix) + 1;
            }
        }

        return $fullPrefix.str_pad((string) $nextSeq, $padLength, '0', STR_PAD_LEFT);
    }
}
