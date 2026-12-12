<?php

declare(strict_types=1);

namespace App\Exceptions\Transaction;

use App\DTOs\Inventory\StockShortage;
use Illuminate\Validation\ValidationException;

class InsufficientStockException extends ValidationException
{
    public ?string $productName = null;

    public float $currentStock = 0.0;

    public float $requestedQty = 0.0;

    /**
     * @var array<int, StockShortage>
     */
    public array $shortages = [];

    /**
     * Factory method untuk membuat validation exception dengan detail item tunggal.
     */
    public static function forItem(
        string $productName,
        float $currentStock,
        float $requestedQty,
        string $errorKey = 'items',
        ?string $customMessage = null,
    ): self {
        $message = $customMessage
            ?? "Stok {$productName} tidak mencukupi (Tersedia: {$currentStock}, Diminta: {$requestedQty}) dan memerlukan otorisasi supervisor.";

        /** @var self $exception */
        $exception = static::withMessages([
            $errorKey => $message,
        ]);

        $exception->productName = $productName;
        $exception->currentStock = $currentStock;
        $exception->requestedQty = $requestedQty;

        return $exception;
    }

    /**
     * Factory method untuk satu atau lebih kekurangan stok dari StockAvailabilityService.
     *
     * @param  array<int, StockShortage>  $shortages
     */
    public static function forShortages(
        array $shortages,
        ?string $prefix = null,
        string $errorKey = 'items',
    ): self {
        $label = $prefix ?: 'Stok tidak mencukupi';
        $summaries = array_map(
            static fn (StockShortage $shortage): string => $shortage->formatSummary(),
            $shortages
        );

        $message = $label.': '.implode('; ', $summaries).'.';

        /** @var self $exception */
        $exception = static::withMessages([
            $errorKey => $message,
        ]);

        $exception->shortages = $shortages;
        if (isset($shortages[0])) {
            $exception->productName = $shortages[0]->name;
            $exception->currentStock = $shortages[0]->available;
            $exception->requestedQty = $shortages[0]->requested;
        }

        return $exception;
    }
}
