<?php

declare(strict_types=1);

namespace Tests\Unit\DTOs\Transaction;

use App\DTOs\Transaction\CreateTransactionDTO;
use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Enums\PaymentTermEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionTypeEnum;
use Error;
use PHPUnit\Framework\TestCase;

class CreateTransactionDTOTest extends TestCase
{
    public function test_dto_instantiation_and_immutability(): void
    {
        $item1 = new CreateTransactionItemDTO(
            productId: 'prod-uuid-1',
            qty: 3.0,
            price: 50000.0,
            discountAmount: 5000.0,
            notes: 'Extra hot',
            productName: 'Kopi Espresso',
            sku: 'ESP-01',
            metadata: ['sugar' => 'less', 'table' => 'T-01']
        );

        // Subtotal must be calculated correctly: (3 * 50,000) - 5,000 = 145,000
        $this->assertSame(145000.0, $item1->subtotal);
        $this->assertSame('prod-uuid-1', $item1->productId);
        $this->assertSame(['sugar' => 'less', 'table' => 'T-01'], $item1->metadata);

        // Verify immutability of readonly class
        $this->expectException(Error::class);
        /** @phpstan-ignore-next-line */
        $item1->price = 60000.0;
    }

    public function test_create_transaction_dto_from_array(): void
    {
        $data = [
            'outlet_id' => 'outlet-uuid-1',
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_date' => '2026-11-01 14:00:00',
            'items' => [
                [
                    'product_id' => 'p1',
                    'qty' => 2,
                    'price' => 25000,
                    'discount_amount' => 5000,
                    'product_name' => 'Cold Brew',
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => 'pm-cash',
                    'amount' => 45000,
                ],
            ],
            'notes' => 'Customer VIP',
            'payment_term' => 'cash',
        ];

        $dto = CreateTransactionDTO::fromArray($data);

        $this->assertSame('outlet-uuid-1', $dto->outletId);
        $this->assertSame(SalesChannelEnum::POS, $dto->channel);
        $this->assertSame(TransactionTypeEnum::WalkIn, $dto->type);
        $this->assertSame(PaymentTermEnum::Cash, $dto->paymentTerm);
        $this->assertCount(1, $dto->items);
        $this->assertSame(45000.0, $dto->items[0]->subtotal);
        $this->assertSame('Customer VIP', $dto->notes);
    }
}
