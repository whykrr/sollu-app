<?php

declare(strict_types=1);

namespace App\Exceptions\Transaction;

use DomainException;
use Throwable;

class InsufficientStockException extends DomainException
{
    public function __construct(
        string $message = 'Stok tidak mencukupi dan memerlukan otorisasi supervisor.',
        public ?string $productName = null,
        public float $currentStock = 0.0,
        public float $requestedQty = 0.0,
        int $code = 422,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Factory method untuk membuat exception dengan detail item lengkap.
     */
    public static function forItem(string $productName, float $currentStock, float $requestedQty): self
    {
        $message = "Stok {$productName} tidak mencukupi (Tersedia: {$currentStock}, Diminta: {$requestedQty}) dan memerlukan otorisasi supervisor.";

        return new self(
            message: $message,
            productName: $productName,
            currentStock: $currentStock,
            requestedQty: $requestedQty,
        );
    }
}
