<?php

declare(strict_types=1);

namespace App\DTOs\Transaction;

use App\Enums\TransactionPaymentStatus;

readonly class CalculatedTransactionDTO
{
    /**
     * @param  array<int, CreateTransactionItemDTO|array<string, mixed>>  $items
     */
    public function __construct(
        public float $subtotal,
        public float $discountAmount,
        public float $taxAmount,
        public float $shippingFee,
        public float $serviceChargeAmount,
        public float $total,
        public float $totalPaid,
        public float $balanceDue,
        public TransactionPaymentStatus $paymentStatus,
        public array $items = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'subtotal' => $this->subtotal,
            'discount_amount' => $this->discountAmount,
            'tax_amount' => $this->taxAmount,
            'shipping_fee' => $this->shippingFee,
            'service_charge' => $this->serviceChargeAmount,
            'service_charge_amount' => $this->serviceChargeAmount,
            'total' => $this->total,
            'total_paid' => $this->totalPaid,
            'balance_due' => $this->balanceDue,
            'payment_status' => $this->paymentStatus,
            'items' => array_map(
                fn ($item) => $item instanceof CreateTransactionItemDTO ? $item->toArray() : $item,
                $this->items
            ),
        ];
    }
}
