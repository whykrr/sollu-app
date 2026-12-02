<?php

declare(strict_types=1);

namespace App\Services\App\Transaction\Drivers;

use App\Contracts\Transaction\TransactionChannelDriverInterface;
use App\DTOs\Transaction\CalculatedTransactionDTO;
use App\DTOs\Transaction\CreateTransactionDTO;
use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Events\Transaction\TransactionCompleted;
use App\Models\Outlet;
use App\Models\Sales\Shift;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Transaction\StockGuardService;
use App\Services\App\Transaction\TransactionService;
use InvalidArgumentException;

class PosChannelDriver implements TransactionChannelDriverInterface
{
    public function __construct(
        protected StockGuardService $stockGuardService
    ) {}

    /**
     * Validate POS transaction payload.
     */
    public function validate(CreateTransactionDTO $dto, Outlet $outlet, User $actor): void
    {
        if (empty($dto->items)) {
            throw new InvalidArgumentException('Transaksi POS wajib memiliki minimal 1 item produk/jasa.');
        }

        // Shift cashier validation if enabled on outlet
        $shiftRequired = (bool) $outlet->settings()
            ->where('category', 'shift')
            ->where('key', 'shift_cashier')
            ->value('value');

        if ($shiftRequired) {
            if (empty($dto->shiftId)) {
                throw new InvalidArgumentException('Shift kasir aktif wajib diisi untuk transaksi POS.');
            }

            $shiftExists = Shift::where('id', $dto->shiftId)
                ->where('outlet_id', $outlet->id)
                ->where('status', 'active')
                ->exists();

            if (! $shiftExists) {
                throw new InvalidArgumentException('Shift kasir tidak ditemukan atau sudah ditutup.');
            }
        }

        // Validasi ketersediaan stok fisik & otorisasi supervisor via StockGuardService
        $supervisor = null;
        $supervisorPin = null;

        if (! empty($dto->metadata['supervisor_id'])) {
            $supervisor = User::where('id', $dto->metadata['supervisor_id'])
                ->where('business_id', $outlet->business_id)
                ->first();
            $supervisorPin = $dto->metadata['supervisor_pin'] ?? null;
        }

        $this->stockGuardService->validateStockAvailability(
            $dto->items,
            $outlet,
            $actor,
            $supervisor,
            $supervisorPin
        );
    }

    /**
     * Calculate item subtotals, taxes, charges, and payment balance.
     */
    public function calculate(CreateTransactionDTO $dto, Outlet $outlet): CalculatedTransactionDTO
    {
        $grossSubtotal = 0.0;
        $totalItemDiscounts = 0.0;
        $calculatedItems = [];

        foreach ($dto->items as $item) {
            $itemDto = $item instanceof CreateTransactionItemDTO ? $item : CreateTransactionItemDTO::fromArray((array) $item);
            $lineGross = (float) ($itemDto->qty * $itemDto->price);
            $lineDiscount = (float) $itemDto->discountAmount;
            $lineSubtotal = max(0.0, round($lineGross - $lineDiscount, 4));

            $grossSubtotal += $lineGross;
            $totalItemDiscounts += $lineDiscount;

            $calculatedItems[] = new CreateTransactionItemDTO(
                productId: $itemDto->productId,
                qty: $itemDto->qty,
                price: $itemDto->price,
                productItemId: $itemDto->productItemId,
                inventoryItemId: $itemDto->inventoryItemId,
                discountAmount: $lineDiscount,
                notes: $itemDto->notes,
                productName: $itemDto->productName,
                sku: $itemDto->sku,
                uomName: $itemDto->uomName,
                subtotal: $lineSubtotal,
                unitCogs: $itemDto->unitCogs,
                promoName: $itemDto->promoName,
                metadata: $itemDto->metadata,
            );
        }

        $subtotal = round($grossSubtotal - $totalItemDiscounts, 4);
        $transactionDiscount = (float) $dto->discountAmount;
        $taxAmount = (float) $dto->taxAmount;
        $shippingFee = (float) $dto->shippingFee;
        $serviceChargeAmount = (float) $dto->serviceChargeAmount;

        $total = max(0.0, round($subtotal - $transactionDiscount + $taxAmount + $shippingFee + $serviceChargeAmount, 4));

        $totalPaid = 0.0;
        if (! empty($dto->payments)) {
            foreach ($dto->payments as $payment) {
                $totalPaid += (float) ($payment['amount'] ?? 0.0);
            }
        }
        $totalPaid = round($totalPaid, 4);
        $balanceDue = max(0.0, round($total - $totalPaid, 4));

        $paymentStatus = match (true) {
            $totalPaid >= $total && $total > 0 => TransactionPaymentStatus::Paid,
            $totalPaid > 0 && $totalPaid < $total => TransactionPaymentStatus::Partial,
            $totalPaid <= 0 && $total > 0 => TransactionPaymentStatus::Unpaid,
            default => TransactionPaymentStatus::Paid,
        };

        return new CalculatedTransactionDTO(
            subtotal: $subtotal,
            discountAmount: round($totalItemDiscounts + $transactionDiscount, 4),
            taxAmount: $taxAmount,
            shippingFee: $shippingFee,
            serviceChargeAmount: $serviceChargeAmount,
            total: $total,
            totalPaid: $totalPaid,
            balanceDue: $balanceDue,
            paymentStatus: $paymentStatus,
            items: $calculatedItems,
        );
    }

    /**
     * Fulfill transaction: post-processing, event dispatching, and stock deduction.
     */
    public function fulfill(Transaction $transaction, CreateTransactionDTO $dto, Outlet $outlet, User $actor): Transaction
    {
        $statusVal = $transaction->status instanceof TransactionStatus
            ? $transaction->status->value
            : (string) $transaction->status;

        $isCompleted = in_array($statusVal, ['completed', 'paid'], true)
            || $transaction->payment_status === TransactionPaymentStatus::Paid;

        if ($isCompleted) {
            TransactionCompleted::dispatch($transaction);
        }

        return $transaction->load(['items', 'payments']);
    }

    /**
     * Helper to process full creation pipeline via TransactionService.
     */
    public function process(CreateTransactionDTO $dto, Outlet $outlet, User $actor): Transaction
    {
        return app(TransactionService::class)->createTransaction($dto, $outlet, $actor);
    }
}
