<?php

declare(strict_types=1);

namespace Tests\Unit\Draft;

use App\Enums\DraftDocumentTypeEnum;
use App\Services\App\Draft\DraftSummaryBuilder;
use PHPUnit\Framework\TestCase;

class DraftSummaryBuilderTest extends TestCase
{
    private DraftSummaryBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new DraftSummaryBuilder;
    }

    public function test_builds_purchase_order_summary_from_partial_payload(): void
    {
        $result = $this->builder->build(DraftDocumentTypeEnum::PurchaseOrder, [
            'supplier_name' => 'PT Kopi Nusantara',
            'items' => [
                ['qty' => 10, 'unit_cost' => 50000],
                ['qty' => 2, 'unit_cost' => 25000],
            ],
        ]);

        $this->assertSame('PO - PT Kopi Nusantara (2 barang)', $result['title']);
        $this->assertSame(2, $result['summary_meta']['item_count']);
        $this->assertSame(550000.0, $result['summary_meta']['estimated_total']);
    }

    public function test_never_throws_on_completely_empty_payload(): void
    {
        foreach (DraftDocumentTypeEnum::cases() as $case) {
            $result = $this->builder->build($case, []);
            $this->assertNotEmpty($result['title']);
            $this->assertIsArray($result['summary_meta']);
        }
    }

    public function test_respects_custom_title_and_pos_conversion_line_counts(): void
    {
        $result = $this->builder->build(
            DraftDocumentTypeEnum::StockConversion,
            [
                'mode' => 'one_to_many',
                'input_items' => [['inventory_item_id' => 'a']],
                'output_items' => [['inventory_item_id' => 'b'], ['inventory_item_id' => 'c']],
            ],
            null,
            'Pecah Karung Beras Pagi'
        );

        $this->assertSame('Pecah Karung Beras Pagi', $result['title']);
        $this->assertSame(3, $result['summary_meta']['item_count']);
        $this->assertSame(1, $result['summary_meta']['input_count']);
        $this->assertSame(2, $result['summary_meta']['output_count']);
    }

    public function test_builds_stock_opname_summary(): void
    {
        $result = $this->builder->build(DraftDocumentTypeEnum::StockOpname, [
            'is_blind_count' => true,
            'items' => [['inventory_item_id' => 'a'], ['inventory_item_id' => 'b']],
        ]);

        $this->assertSame('Opname Cepat (Blind Count) (2 barang)', $result['title']);
        $this->assertTrue($result['summary_meta']['is_blind_count']);
        $this->assertSame(2, $result['summary_meta']['item_count']);
    }
}
