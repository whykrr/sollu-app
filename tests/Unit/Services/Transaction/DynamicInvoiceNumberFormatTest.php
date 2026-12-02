<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Transaction;

use App\Models\Outlet;
use App\Services\App\Transaction\DynamicInvoiceNumberService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class DynamicInvoiceNumberFormatTest extends TestCase
{
    private DynamicInvoiceNumberService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DynamicInvoiceNumberService;
    }

    public function test_token_replacement_for_dates_and_outlet(): void
    {
        $outlet = new Outlet(['name' => 'Mitra Bangunan Utama']);
        $date = Carbon::create(2026, 11, 1, 10, 0, 0);

        $template = '{PREFIX}/{YYYY}/{YY}/{MM}/{DD}/{OUTLET}/{SEQ:4}';
        $rendered = $this->service->render($template, $outlet, $date, 1, 'INV');

        $this->assertSame('INV/2026/26/11/01/MBU/0001', $rendered);

        $parsedOnly = $this->service->parseTemplate($template, $outlet, $date, 'FAKTUR');
        $this->assertSame('FAKTUR/2026/26/11/01/MBU/{SEQ:4}', $parsedOnly);
    }

    public function test_sequence_formatting_and_padding(): void
    {
        $this->assertSame('0001', $this->service->formatSequence(1, 4));
        $this->assertSame('000001', $this->service->formatSequence(1, 6));
        $this->assertSame('0042', $this->service->formatSequence(42, 4));
        $this->assertSame('000042', $this->service->formatSequence(42, 6));

        $outlet = new Outlet(['name' => 'Solo']);
        $date = Carbon::create(2026, 5, 20);

        $render4 = $this->service->render('INV/{YYYY}/{OUTLET}/{SEQ:4}', $outlet, $date, 7);
        $render6 = $this->service->render('INV/{YYYY}/{OUTLET}/{SEQ:6}', $outlet, $date, 7);

        $this->assertSame('INV/2026/SOL/0007', $render4);
        $this->assertSame('INV/2026/SOL/000007', $render6);
    }
}
