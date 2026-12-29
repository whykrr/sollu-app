<?php

declare(strict_types=1);

namespace Tests\Unit\Draft;

use App\Enums\DraftDocumentTypeEnum;
use PHPUnit\Framework\TestCase;

class DraftDocumentTypeEnumTest extends TestCase
{
    public function test_enum_contains_all_15_web_types_and_3_pos_types(): void
    {
        $this->assertCount(15, DraftDocumentTypeEnum::cases());
        $this->assertEqualsCanonicalizing([
            'stock_adjustment',
            'stock_conversion',
            'stock_transfer',
        ], DraftDocumentTypeEnum::posValues());
    }

    public function test_master_data_and_promotion_are_not_outlet_scoped(): void
    {
        $this->assertFalse(DraftDocumentTypeEnum::Product->isOutletScoped());
        $this->assertFalse(DraftDocumentTypeEnum::Service->isOutletScoped());
        $this->assertFalse(DraftDocumentTypeEnum::Promotion->isOutletScoped());
        $this->assertTrue(DraftDocumentTypeEnum::PurchaseOrder->isOutletScoped());
        $this->assertTrue(DraftDocumentTypeEnum::StockTransfer->isOutletScoped());
        $this->assertTrue(DraftDocumentTypeEnum::StockOpname->isOutletScoped());
    }

    public function test_binary_field_flags_match_product_service_and_cash_flow(): void
    {
        $this->assertTrue(DraftDocumentTypeEnum::Product->hasBinaryFields());
        $this->assertTrue(DraftDocumentTypeEnum::Service->hasBinaryFields());
        $this->assertTrue(DraftDocumentTypeEnum::CashFlow->hasBinaryFields());
        $this->assertFalse(DraftDocumentTypeEnum::StockAdjustment->hasBinaryFields());
    }
}
