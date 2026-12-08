<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Models\Outlet;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SalesInvoiceNumberService
{
    public function __construct(
        private readonly SalesInvoiceSettingResolver $settingResolver,
    ) {}

    public function resolveOutletInitial(Outlet $outlet): string
    {
        $name = trim($outlet->name ?? $outlet->slug ?? 'OUTLET');
        $words = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) >= 2) {
            $initial = '';
            foreach ($words as $word) {
                $initial .= mb_substr(preg_replace('/[^a-zA-Z0-9]/', '', $word) ?? '', 0, 1);
            }
            $initial = strtoupper($initial);

            return ! empty($initial) ? substr($initial, 0, 4) : 'OT';
        }

        $cleaned = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $name) ?? '');

        return mb_substr($cleaned ?: 'OUT', 0, 3);
    }

    public function parseTemplate(
        string $template,
        Outlet $outlet,
        DateTimeInterface $date,
        string $prefix = 'INV'
    ): string {
        return strtr($template, [
            '{PREFIX}' => $prefix,
            '{YYYY}' => $date->format('Y'),
            '{YY}' => $date->format('y'),
            '{MM}' => $date->format('m'),
            '{DD}' => $date->format('d'),
            '{OUTLET}' => $this->resolveOutletInitial($outlet),
        ]);
    }

    public function render(
        string $template,
        Outlet $outlet,
        DateTimeInterface $date,
        int $sequence,
        string $prefix = 'INV'
    ): string {
        $parsed = $this->parseTemplate($template, $outlet, $date, $prefix);

        return preg_replace_callback('/\{SEQ(?::(\d+))?\}/', function ($matches) use ($sequence) {
            $padding = isset($matches[1]) ? (int) $matches[1] : 4;

            return str_pad((string) $sequence, max(1, $padding), '0', STR_PAD_LEFT);
        }, $parsed) ?? $parsed;
    }

    /**
     * Generate a temporary unique draft number so drafts do not consume official invoice sequences.
     */
    public function generateDraftNumber(Outlet $outlet, ?DateTimeInterface $date = null): string
    {
        $date = $date ? Carbon::instance($date) : Carbon::now();
        $initial = $this->resolveOutletInitial($outlet);

        return sprintf('DRF/%s/%s/%s', $date->format('ymd'), $initial, strtoupper(Str::random(5)));
    }

    /**
     * Generate the official sequential invoice number with pessimistic lock.
     */
    public function generateOfficialNumber(Outlet $outlet, ?DateTimeInterface $date = null): string
    {
        $date = $date ? Carbon::instance($date) : Carbon::now();
        $settings = $this->settingResolver->resolve($outlet);

        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9\-_]/', '', $settings['invoice_prefix']) ?: 'INV', 0, 10));
        $template = trim($settings['invoice_number_format']) ?: '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}';

        $parsedWithTokens = $this->parseTemplate($template, $outlet, $date, $prefix);
        $seqPos = strpos($parsedWithTokens, '{SEQ');
        $searchPrefix = $seqPos !== false ? substr($parsedWithTokens, 0, $seqPos) : $parsedWithTokens;

        $query = DB::table('transaction_invoices')
            ->join('transactions', 'transaction_invoices.transaction_id', '=', 'transactions.id')
            ->where('transactions.business_id', $outlet->business_id)
            ->where('transactions.outlet_id', $outlet->id)
            ->where('transaction_invoices.invoice_number', 'like', $searchPrefix.'%');

        if ($settings['invoice_reset_period'] === 'monthly') {
            $query->whereBetween('transaction_invoices.invoice_date', [
                $date->copy()->startOfMonth()->toDateString(),
                $date->copy()->endOfMonth()->toDateString(),
            ]);
        } elseif ($settings['invoice_reset_period'] === 'yearly') {
            $query->whereBetween('transaction_invoices.invoice_date', [
                $date->copy()->startOfYear()->toDateString(),
                $date->copy()->endOfYear()->toDateString(),
            ]);
        }

        $lastNumber = $query->orderByDesc('transaction_invoices.invoice_number')
            ->lockForUpdate()
            ->value('transaction_invoices.invoice_number');

        $sequence = 1;
        if (is_string($lastNumber) && $lastNumber !== '') {
            $suffix = substr($lastNumber, strlen($searchPrefix));
            if (preg_match('/^(\d+)/', $suffix, $matches)) {
                $sequence = ((int) $matches[1]) + 1;
            } elseif (preg_match('/(\d+)$/', $lastNumber, $matches)) {
                $sequence = ((int) $matches[1]) + 1;
            }
        }

        return $this->render($template, $outlet, $date, $sequence, $prefix);
    }
}
