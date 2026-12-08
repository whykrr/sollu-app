<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\FeatureEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionStatus;
use PHPUnit\Framework\TestCase;

class TransactionEnumsIntegrityTest extends TestCase
{
    public function test_transaction_status_enum_cases_and_labels(): void
    {
        $cases = TransactionStatus::cases();
        $this->assertCount(5, $cases);

        $values = array_column($cases, 'value');
        $this->assertSame(['draft', 'pending_approval', 'completed', 'cancelled', 'void'], $values);

        // Memastikan legacy ambigu paid & unpaid telah dibuang dari lifecycle status
        $this->assertNotContains('paid', $values);
        $this->assertNotContains('unpaid', $values);

        $expected = [
            TransactionStatus::Draft->value => ['label' => 'Draf', 'color' => 'neutral'],
            TransactionStatus::PendingApproval->value => ['label' => 'Menunggu Persetujuan', 'color' => 'warning'],
            TransactionStatus::Completed->value => ['label' => 'Selesai', 'color' => 'success'],
            TransactionStatus::Cancelled->value => ['label' => 'Dibatalkan', 'color' => 'danger'],
            TransactionStatus::Void->value => ['label' => 'Void', 'color' => 'danger'],
        ];

        foreach ($cases as $case) {
            $this->assertSame($expected[$case->value]['label'], $case->label());
            $this->assertSame($expected[$case->value]['color'], $case->color());
        }
    }

    public function test_sales_channel_enum_cases_and_initials(): void
    {
        $cases = SalesChannelEnum::cases();
        $this->assertCount(4, $cases);

        $values = array_column($cases, 'value');
        $this->assertSame(['pos', 'wholesale', 'online', 'marketplace'], $values);

        $expected = [
            SalesChannelEnum::POS->value => ['label' => 'Kasir POS', 'initial' => 'POS'],
            SalesChannelEnum::Wholesale->value => ['label' => 'Wholesale (Penjualan B2B)', 'initial' => 'WS'],
            SalesChannelEnum::Online->value => ['label' => 'Toko Online', 'initial' => 'ONL'],
            SalesChannelEnum::Marketplace->value => ['label' => 'Marketplace Integration', 'initial' => 'MKT'],
        ];

        foreach ($cases as $case) {
            $this->assertSame($expected[$case->value]['label'], $case->label());
            $this->assertSame($expected[$case->value]['initial'], $case->initial());
        }
    }

    public function test_feature_enum_sales_invoice_and_cash_flow_codes(): void
    {
        $this->assertSame('sales_invoice', FeatureEnum::SALES_INVOICE->value);
        $this->assertSame('cash_flow', FeatureEnum::CASH_FLOW->value);
    }
}
