<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Enums\CashFlowTypeEnum;
use App\Models\Transactions\CashTransaction;
use App\Services\App\SalesInvoice\SalesInvoicePdfService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class CashVoucherPdfService
{
    public function __construct(
        private readonly SalesInvoicePdfService $invoicePdfService,
    ) {}

    public function generateVoucherPdf(CashTransaction $cashTransaction): Response
    {
        $cashTransaction->loadMissing([
            'outlet:id,business_id,name,address,phone,email',
            'outlet.business',
            'category:id,name,type,code',
            'paymentMethod:id,name,type',
            'shift:id,shift_number',
            'creator:id,name',
            'approver:id,name',
        ]);

        $typeVal = $cashTransaction->type instanceof CashFlowTypeEnum
            ? $cashTransaction->type->value
            : (string) $cashTransaction->type;

        $title = $typeVal === CashFlowTypeEnum::CashIn->value
            ? 'BUKTI KAS MASUK'
            : 'BUKTI KAS KELUAR';

        $filename = str_replace(['/', '\\'], '_', $cashTransaction->reference_number).'.pdf';

        $pdf = Pdf::loadView('pdf.transactions.cash-voucher', [
            'business' => $cashTransaction->outlet?->business,
            'outlet' => $cashTransaction->outlet,
            'title' => $title,
            'subtitle' => $cashTransaction->reference_number,
            'cashTransaction' => $cashTransaction,
            'terbilang' => $this->invoicePdfService->terbilang((int) round((float) $cashTransaction->amount)).' Rupiah',
        ])->setPaper('a4', 'portrait');

        return new Response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }
}
