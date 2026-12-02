<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Transaction;

use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Transaction\TransactionSodService;
use PHPUnit\Framework\TestCase;

class TransactionSodPolicyTest extends TestCase
{
    protected TransactionSodService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new TransactionSodService;
    }

    public function test_requires_supervision_returns_true_for_void_action(): void
    {
        $actor = new User;
        $actor->id = 'user-1';
        $actor->is_root_user = false;

        $transaction = new Transaction;
        $transaction->id = 'trx-1';
        $transaction->created_by = 'user-1';

        // 1. Saat fitur DOUBLE_AUTHORIZATION aktif
        $this->assertTrue(
            $this->service->requiresSupervisionForVoid($transaction, $actor, featureEnabled: true),
            'Aksi void harus membutuhkan supervisi saat fitur DOUBLE_AUTHORIZATION aktif.'
        );

        // 2. Saat fitur DOUBLE_AUTHORIZATION nonaktif
        $this->assertFalse(
            $this->service->requiresSupervisionForVoid($transaction, $actor, featureEnabled: false),
            'Aksi void tidak memerlukan supervisi saat fitur DOUBLE_AUTHORIZATION nonaktif.'
        );

        // 3. Root user selalu bypass mutlak
        $rootUser = new User;
        $rootUser->id = 'root-user';
        $rootUser->is_root_user = true;

        $this->assertFalse(
            $this->service->requiresSupervisionForVoid($transaction, $rootUser, featureEnabled: true),
            'Root user harus selalu bypass supervisi void.'
        );
    }

    public function test_requires_supervision_detects_price_below_cogs(): void
    {
        // 1. Harga jual di bawah modal (Rp 8.000 < Rp 10.000)
        $this->assertTrue(
            $this->service->requiresSupervisionForPriceOverride(price: 8000.0, cogs: 10000.0),
            'Harga jual di bawah modal wajib memerlukan supervisi.'
        );

        // 2. Harga jual di atas modal (Rp 12.000 > Rp 10.000)
        $this->assertFalse(
            $this->service->requiresSupervisionForPriceOverride(price: 12000.0, cogs: 10000.0),
            'Harga jual di atas modal tidak memerlukan supervisi khusus modal.'
        );

        // 3. Harga jual sama dengan modal (Rp 10.000 == Rp 10.000)
        $this->assertFalse(
            $this->service->requiresSupervisionForPriceOverride(price: 10000.0, cogs: 10000.0),
            'Harga jual pas impas (break-even) tidak memerlukan supervisi harga di bawah modal.'
        );
    }

    public function test_requires_supervision_detects_negative_stock_when_disabled(): void
    {
        // Mock outlet dengan allow_sell_negative_stock = false
        $outletMock = $this->createMock(Outlet::class);
        $outletMock->method('isNegativeStockAllowed')->willReturn(false);

        // 1. Stok habis (stok 0, diminta 1)
        $itemsWithInsufficientStock = [
            ['stock' => 0, 'qty' => 1, 'track_inventory' => true],
        ];

        $this->assertTrue(
            $this->service->requiresSupervisionForNegativeStock($outletMock, $itemsWithInsufficientStock),
            'Penjualan stok 0 saat negative stock dimatikan harus memerlukan supervisi.'
        );

        // 2. Stok mencukupi (stok 5, diminta 2)
        $itemsWithSufficientStock = [
            ['stock' => 5, 'qty' => 2, 'track_inventory' => true],
        ];

        $this->assertFalse(
            $this->service->requiresSupervisionForNegativeStock($outletMock, $itemsWithSufficientStock),
            'Penjualan saat stok cukup tidak memerlukan supervisi stok minus.'
        );

        // 3. Outlet dengan allow_sell_negative_stock = true
        $outletAllowedMock = $this->createMock(Outlet::class);
        $outletAllowedMock->method('isNegativeStockAllowed')->willReturn(true);

        $this->assertFalse(
            $this->service->requiresSupervisionForNegativeStock($outletAllowedMock, $itemsWithInsufficientStock),
            'Jika allow_sell_negative_stock aktif, tidak memerlukan supervisi khusus.'
        );
    }
}
