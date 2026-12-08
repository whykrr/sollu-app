<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class SalesInvoicePdfService
{
    public function __construct(
        private readonly SalesInvoiceSettingResolver $settingResolver,
    ) {}

    public function generateInvoicePdf(Transaction $transaction): Response
    {
        $transaction->loadMissing([
            'outlet:id,business_id,name,address,phone,email',
            'outlet.business',
            'customer:id,name,phone,email,address',
            'invoice',
            'items:id,transaction_id,product_name,sku,uom_name,price,qty,discount_amount,subtotal,notes',
            'payments:id,transaction_id,payment_method_id,amount,change_amount,payment_reference,payment_date,notes',
            'payments.paymentMethod:id,name,type',
            'creator:id,name',
        ]);

        $settings = $this->settingResolver->resolve($transaction->outlet);
        $invoiceNumber = $transaction->invoice?->invoice_number ?? $transaction->transaction_number;
        $filename = str_replace(['/', '\\'], '_', $invoiceNumber).'.pdf';

        $pdf = Pdf::loadView('pdf.transactions.sales-invoice', [
            'business' => $transaction->outlet?->business,
            'outlet' => $transaction->outlet,
            'title' => 'FAKTUR PENJUALAN',
            'subtitle' => $invoiceNumber,
            'transaction' => $transaction,
            'invoice' => $transaction->invoice,
            'showSignatureBlock' => (bool) ($settings['show_signature_block'] ?? true),
            'terbilang' => $this->terbilang((int) round((float) $transaction->total)).' Rupiah',
        ])->setPaper('a4', 'portrait');

        return new Response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    public function generateDeliveryNotePdf(Transaction $transaction): Response
    {
        $transaction->loadMissing([
            'outlet:id,business_id,name,address,phone,email',
            'outlet.business',
            'customer:id,name,phone,email,address',
            'invoice',
            'items:id,transaction_id,product_name,sku,uom_name,price,qty,discount_amount,subtotal,notes',
            'creator:id,name',
        ]);

        $invoiceNumber = $transaction->invoice?->invoice_number ?? $transaction->transaction_number;
        $sjNumber = 'SJ-'.str_replace(['/', '\\'], '-', $invoiceNumber);

        $pdf = Pdf::loadView('pdf.transactions.delivery-note', [
            'business' => $transaction->outlet?->business,
            'outlet' => $transaction->outlet,
            'title' => 'SURAT JALAN',
            'subtitle' => $sjNumber,
            'transaction' => $transaction,
            'invoice' => $transaction->invoice,
            'sjNumber' => $sjNumber,
        ])->setPaper('a4', 'portrait');

        return new Response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$sjNumber.'.pdf"',
        ]);
    }

    public function generatePaymentReceiptPdf(Transaction $transaction, TransactionPayment $payment): Response
    {
        $transaction->loadMissing([
            'outlet:id,business_id,name,address,phone,email',
            'outlet.business',
            'customer:id,name,phone,email,address',
            'invoice',
        ]);
        $payment->loadMissing(['paymentMethod:id,name,type', 'creator:id,name']);

        $netAmount = max(0.0, (float) $payment->amount - (float) $payment->change_amount);
        $receiptNumber = 'KWT-'.strtoupper(substr($payment->id, 0, 8));

        $pdf = Pdf::loadView('pdf.transactions.payment-receipt', [
            'business' => $transaction->outlet?->business,
            'outlet' => $transaction->outlet,
            'title' => 'KWITANSI PEMBAYARAN',
            'subtitle' => $receiptNumber,
            'transaction' => $transaction,
            'invoice' => $transaction->invoice,
            'payment' => $payment,
            'netAmount' => $netAmount,
            'receiptNumber' => $receiptNumber,
            'terbilang' => $this->terbilang((int) round($netAmount)).' Rupiah',
        ])->setPaper('a4', 'portrait');

        return new Response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$receiptNumber.'.pdf"',
        ]);
    }

    public function terbilang(int $number): string
    {
        if ($number === 0) {
            return 'Nol';
        }

        if ($number < 0) {
            return 'Minus '.$this->terbilang(abs($number));
        }

        $words = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];

        return match (true) {
            $number < 12 => $words[$number],
            $number < 20 => $this->terbilang($number - 10).' Belas',
            $number < 100 => trim($this->terbilang(intdiv($number, 10)).' Puluh '.$this->terbilang($number % 10)),
            $number < 200 => trim('Seratus '.$this->terbilang($number - 100)),
            $number < 1000 => trim($this->terbilang(intdiv($number, 100)).' Ratus '.$this->terbilang($number % 100)),
            $number < 2000 => trim('Seribu '.$this->terbilang($number - 1000)),
            $number < 1000000 => trim($this->terbilang(intdiv($number, 1000)).' Ribu '.$this->terbilang($number % 1000)),
            $number < 1000000000 => trim($this->terbilang(intdiv($number, 1000000)).' Juta '.$this->terbilang($number % 1000000)),
            default => trim($this->terbilang(intdiv($number, 1000000000)).' Miliar '.$this->terbilang($number % 1000000000)),
        };
    }
}
