<?php

declare(strict_types=1);

namespace Tests\Unit\DTOs;

use App\DTOs\Transaction\CreateTransactionItemDTO;
use PHPUnit\Framework\TestCase;

class TransactionDTOTest extends TestCase
{
    public function test_create_transaction_item_dto_instantiation(): void
    {
        $dto = new CreateTransactionItemDTO(
            productId: 'prod-123',
            qty: 5.5,
            price: 25000.0,
            productItemId: 'pi-456',
            inventoryItemId: 'inv-789',
            discountAmount: 5000.0,
            notes: 'Test Item Note'
        );

        $this->assertSame('prod-123', $dto->productId);
        $this->assertSame(5.5, $dto->qty);
        $this->assertSame(25000.0, $dto->price);
        $this->assertSame('pi-456', $dto->productItemId);
        $this->assertSame('inv-789', $dto->inventoryItemId);
        $this->assertSame(5000.0, $dto->discountAmount);
        $this->assertSame('Test Item Note', $dto->notes);
    }
}
