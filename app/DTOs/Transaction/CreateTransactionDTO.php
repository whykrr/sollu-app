<?php

declare(strict_types=1);

namespace App\DTOs\Transaction;

use App\Enums\PaymentTermEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use Carbon\Carbon;
use DateTimeInterface;

readonly class CreateTransactionDTO
{
    /**
     * @param  array<int, CreateTransactionItemDTO>  $items
     * @param  array<int, array<string, mixed>>  $payments
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public string $outletId,
        public SalesChannelEnum $channel = SalesChannelEnum::POS,
        public ?DateTimeInterface $transactionDate = null,
        public array $items = [],
        public array $payments = [],
        public ?string $businessId = null,
        public ?string $customerId = null,
        public ?string $shiftId = null,
        public TransactionTypeEnum $type = TransactionTypeEnum::WalkIn,
        public ?string $transactionNumber = null,
        public ?string $notes = null,
        public ?string $offlineId = null,
        public ?array $metadata = null,
        public ?string $discountType = null,
        public float $discountValue = 0.0,
        public float $discountAmount = 0.0,
        public ?string $promoCode = null,
        public ?string $promoName = null,
        public float $taxAmount = 0.0,
        public float $shippingFee = 0.0,
        public float $serviceChargeAmount = 0.0,
        public PaymentTermEnum $paymentTerm = PaymentTermEnum::Cash,
        public ?string $paymentTermCode = 'cash',
        public ?DateTimeInterface $dueDate = null,
        public ?TransactionStatus $status = null,
        public ?TransactionPaymentStatus $paymentStatus = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $channel = match (true) {
            isset($data['channel']) && $data['channel'] instanceof SalesChannelEnum => $data['channel'],
            isset($data['channel']) && is_string($data['channel']) => SalesChannelEnum::tryFrom($data['channel']) ?? SalesChannelEnum::POS,
            isset($data['sales_channel']) && is_string($data['sales_channel']) => SalesChannelEnum::tryFrom($data['sales_channel']) ?? SalesChannelEnum::POS,
            default => SalesChannelEnum::POS,
        };

        $type = match (true) {
            isset($data['type']) && $data['type'] instanceof TransactionTypeEnum => $data['type'],
            isset($data['type']) && is_string($data['type']) => TransactionTypeEnum::tryFrom($data['type']) ?? TransactionTypeEnum::WalkIn,
            default => TransactionTypeEnum::WalkIn,
        };

        $paymentTerm = match (true) {
            isset($data['payment_term']) && $data['payment_term'] instanceof PaymentTermEnum => $data['payment_term'],
            isset($data['payment_term']) && is_string($data['payment_term']) => PaymentTermEnum::tryFrom($data['payment_term']) ?? PaymentTermEnum::Cash,
            default => PaymentTermEnum::Cash,
        };

        $status = match (true) {
            isset($data['status']) && $data['status'] instanceof TransactionStatus => $data['status'],
            isset($data['status']) && is_string($data['status']) => TransactionStatus::tryFrom($data['status']),
            default => null,
        };

        $paymentStatus = match (true) {
            isset($data['payment_status']) && $data['payment_status'] instanceof TransactionPaymentStatus => $data['payment_status'],
            isset($data['payment_status']) && is_string($data['payment_status']) => TransactionPaymentStatus::tryFrom($data['payment_status']),
            default => null,
        };

        $transactionDate = match (true) {
            isset($data['transaction_date']) && $data['transaction_date'] instanceof DateTimeInterface => $data['transaction_date'],
            isset($data['transaction_date']) && is_string($data['transaction_date']) => Carbon::parse($data['transaction_date']),
            default => Carbon::now(),
        };

        $dueDate = match (true) {
            isset($data['due_date']) && $data['due_date'] instanceof DateTimeInterface => $data['due_date'],
            isset($data['due_date']) && is_string($data['due_date']) => Carbon::parse($data['due_date']),
            default => null,
        };

        $items = [];
        if (! empty($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                if ($item instanceof CreateTransactionItemDTO) {
                    $items[] = $item;
                } elseif (is_array($item)) {
                    $items[] = CreateTransactionItemDTO::fromArray($item);
                }
            }
        }

        return new self(
            outletId: (string) ($data['outlet_id'] ?? $data['outletId'] ?? ''),
            channel: $channel,
            transactionDate: $transactionDate,
            items: $items,
            payments: (array) ($data['payments'] ?? []),
            businessId: $data['business_id'] ?? $data['businessId'] ?? null,
            customerId: $data['customer_id'] ?? $data['customerId'] ?? null,
            shiftId: $data['shift_id'] ?? $data['shiftId'] ?? null,
            type: $type,
            transactionNumber: $data['transaction_number'] ?? $data['transactionNumber'] ?? null,
            notes: $data['notes'] ?? null,
            offlineId: $data['offline_id'] ?? $data['offlineId'] ?? null,
            metadata: $data['metadata'] ?? null,
            discountType: $data['discount_type'] ?? $data['discountType'] ?? null,
            discountValue: (float) ($data['discount_value'] ?? $data['discountValue'] ?? 0.0),
            discountAmount: (float) ($data['discount_amount'] ?? $data['discountAmount'] ?? 0.0),
            promoCode: $data['promo_code'] ?? $data['promoCode'] ?? null,
            promoName: $data['promo_name'] ?? $data['promoName'] ?? null,
            taxAmount: (float) ($data['tax_amount'] ?? $data['taxAmount'] ?? 0.0),
            shippingFee: (float) ($data['shipping_fee'] ?? $data['shippingFee'] ?? 0.0),
            serviceChargeAmount: (float) ($data['service_charge_amount'] ?? $data['serviceChargeAmount'] ?? 0.0),
            paymentTerm: $paymentTerm,
            paymentTermCode: $data['payment_term_code'] ?? $data['paymentTermCode'] ?? 'cash',
            dueDate: $dueDate,
            status: $status,
            paymentStatus: $paymentStatus,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'customer_id' => $this->customerId,
            'shift_id' => $this->shiftId,
            'channel' => $this->channel->value,
            'type' => $this->type->value,
            'transaction_number' => $this->transactionNumber,
            'transaction_date' => $this->transactionDate?->format('Y-m-d H:i:s'),
            'items' => array_map(fn (CreateTransactionItemDTO $i) => $i->toArray(), $this->items),
            'payments' => $this->payments,
            'notes' => $this->notes,
            'offline_id' => $this->offlineId,
            'metadata' => $this->metadata,
            'discount_type' => $this->discountType,
            'discount_value' => $this->discountValue,
            'discount_amount' => $this->discountAmount,
            'promo_code' => $this->promoCode,
            'promo_name' => $this->promoName,
            'tax_amount' => $this->taxAmount,
            'shipping_fee' => $this->shippingFee,
            'service_charge_amount' => $this->serviceChargeAmount,
            'payment_term' => $this->paymentTerm->value,
            'payment_term_code' => $this->paymentTermCode,
            'due_date' => $this->dueDate?->format('Y-m-d'),
            'status' => $this->status?->value,
            'payment_status' => $this->paymentStatus?->value,
        ];
    }
}
