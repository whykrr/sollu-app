<?php

namespace Tests\Unit\Enums;

use App\Enums\InventoryMovementType;
use App\Support\Enums\FrontendEnumProvider;
use Tests\TestCase;

class InventoryMovementTypeTest extends TestCase
{
    /**
     * Pastikan semua case memiliki label, color, group, dan groupLabel.
     */
    public function test_all_cases_have_metadata(): void
    {
        foreach (InventoryMovementType::cases() as $case) {
            $this->assertNotEmpty($case->label(), "Label untuk case '{$case->value}' tidak boleh kosong.");
            $this->assertNotEmpty($case->color(), "Color untuk case '{$case->value}' tidak boleh kosong.");
            $this->assertNotEmpty($case->group(), "Group untuk case '{$case->value}' tidak boleh kosong.");
            $this->assertNotEmpty($case->groupLabel(), "Group label untuk case '{$case->value}' tidak boleh kosong.");
        }
    }

    /**
     * Pastikan Adjustment memiliki label 'Penyesuaian Stok' dan group 'adjustment'.
     */
    public function test_adjustment_case_metadata(): void
    {
        $adjustment = InventoryMovementType::Adjustment;

        $this->assertEquals('adjustment', $adjustment->value);
        $this->assertEquals('Penyesuaian Stok', $adjustment->label());
        $this->assertEquals('badge-gray', $adjustment->color());
        $this->assertEquals('adjustment', $adjustment->group());
        $this->assertEquals('Penyesuaian & Opname', $adjustment->groupLabel());
        $this->assertFalse($adjustment->isIncrease());
        $this->assertFalse($adjustment->isDecrease());
        $this->assertNotContains('initial_stock', InventoryMovementType::values());
    }

    /**
     * Pastikan method grouped menghasilkan array grup valid.
     */
    public function test_grouped_returns_valid_structure(): void
    {
        $grouped = InventoryMovementType::grouped();

        $this->assertIsArray($grouped);
        $this->assertArrayNotHasKey('Stok Awal', $grouped);
        $this->assertArrayHasKey('Pembelian & Pengadaan', $grouped);
        $this->assertArrayHasKey('Penjualan & Resep', $grouped);
        $this->assertArrayHasKey('Penyesuaian & Opname', $grouped);
        $this->assertArrayHasKey('Transfer Stok', $grouped);

        $totalItems = array_reduce($grouped, fn ($carry, $items) => $carry + count($items), 0);
        $this->assertEquals(count(InventoryMovementType::cases()), $totalItems);
    }

    /**
     * Pastikan InventoryMovementType terdaftar dan ter-transformasi rapi di FrontendEnumProvider.
     */
    public function test_registered_in_frontend_enum_provider(): void
    {
        $data = FrontendEnumProvider::transform(InventoryMovementType::class);

        $this->assertEquals('adjustment', $data['Adjustment']);
        $this->assertArrayNotHasKey('InitialStock', $data);
        $this->assertArrayHasKey('_meta', $data);
        $this->assertArrayHasKey('_options', $data);
        $this->assertArrayHasKey('_grouped', $data);

        $adjMeta = $data['_meta']['adjustment'];
        $this->assertEquals('Penyesuaian Stok', $adjMeta['label']);
        $this->assertEquals('badge-gray', $adjMeta['color']);
    }
}
