<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Models\Outlet;
use App\Services\App\SalesInvoice\SalesInvoiceNumberService;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

class CashFlowNumberService
{
    public function __construct(
        private readonly CashFlowSettingResolver $settingResolver,
        private readonly SalesInvoiceNumberService $invoiceNumberHelper,
    ) {}

    public function generate(Outlet $outlet, ?DateTimeInterface $date = null): string
    {
        $date = $date ? Carbon::instance($date) : Carbon::now();
        $settings = $this->settingResolver->resolve($outlet);

        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9\-_]/', '', $settings['cash_flow_prefix']) ?: 'KAS', 0, 10));
        $template = trim($settings['cash_flow_number_format']) ?: '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}';

        $parsedWithTokens = $this->invoiceNumberHelper->parseTemplate($template, $outlet, $date, $prefix);
        $seqPos = strpos($parsedWithTokens, '{SEQ');
        $searchPrefix = $seqPos !== false ? substr($parsedWithTokens, 0, $seqPos) : $parsedWithTokens;

        $lastNumber = DB::table('cash_transactions')
            ->where('business_id', $outlet->business_id)
            ->where('reference_number', 'like', $searchPrefix.'%')
            ->orderByDesc('reference_number')
            ->lockForUpdate()
            ->value('reference_number');

        $sequence = 1;
        if (is_string($lastNumber) && $lastNumber !== '') {
            $suffix = substr($lastNumber, strlen($searchPrefix));
            if (preg_match('/^(\d+)/', $suffix, $matches)) {
                $sequence = ((int) $matches[1]) + 1;
            } elseif (preg_match('/(\d+)$/', $lastNumber, $matches)) {
                $sequence = ((int) $matches[1]) + 1;
            }
        }

        return $this->invoiceNumberHelper->render($template, $outlet, $date, $sequence, $prefix);
    }
}
