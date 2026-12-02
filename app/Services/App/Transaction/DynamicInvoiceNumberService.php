<?php

declare(strict_types=1);

namespace App\Services\App\Transaction;

use App\Models\Outlet;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

class DynamicInvoiceNumberService
{
    /**
     * Resolve deterministic uppercase outlet initial.
     * >= 2 words: first letter of each word (up to 4 chars)
     * 1 word: first 3 characters
     */
    public function resolveOutletInitial(Outlet $outlet): string
    {
        $name = trim($outlet->name ?? $outlet->slug ?? 'OUTLET');
        $words = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) >= 2) {
            $initial = '';
            foreach ($words as $word) {
                $initial .= mb_substr(preg_replace('/[^a-zA-Z0-9]/', '', $word), 0, 1);
            }
            $initial = strtoupper($initial);

            return ! empty($initial) ? substr($initial, 0, 4) : 'OT';
        }

        $cleaned = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $name));

        return mb_substr($cleaned ?: 'OUT', 0, 3);
    }

    /**
     * Format sequence number with zero padding.
     */
    public function formatSequence(int $sequence, int $padding = 4): string
    {
        return str_pad((string) $sequence, max(1, $padding), '0', STR_PAD_LEFT);
    }

    /**
     * Parse date and entity tokens without sequence.
     */
    public function parseTemplate(
        string $template,
        Outlet $outlet,
        DateTimeInterface $date,
        ?string $prefix = null
    ): string {
        $prefixVal = $prefix ?? 'INV';
        $year4 = $date->format('Y');
        $year2 = $date->format('y');
        $month = $date->format('m');
        $day = $date->format('d');
        $outletInit = $this->resolveOutletInitial($outlet);

        return strtr($template, [
            '{PREFIX}' => $prefixVal,
            '{YYYY}' => $year4,
            '{YY}' => $year2,
            '{MM}' => $month,
            '{DD}' => $day,
            '{OUTLET}' => $outletInit,
        ]);
    }

    /**
     * Render full invoice number with sequence.
     */
    public function render(
        string $template,
        Outlet $outlet,
        DateTimeInterface $date,
        int $sequence,
        ?string $prefix = null
    ): string {
        $parsed = $this->parseTemplate($template, $outlet, $date, $prefix);

        return preg_replace_callback('/\{SEQ(?::(\d+))?\}/', function ($matches) use ($sequence) {
            $padding = isset($matches[1]) ? (int) $matches[1] : 4;

            return $this->formatSequence($sequence, $padding);
        }, $parsed) ?? $parsed;
    }

    /**
     * Generate dynamic invoice number with pessimistic row-level lock.
     */
    public function generate(
        Outlet $outlet,
        ?DateTimeInterface $date = null,
        ?string $template = null,
        ?string $prefix = null
    ): string {
        $date = $date ? Carbon::instance($date) : Carbon::now();

        if ($template === null) {
            $templateSetting = $outlet->settings()
                ->where('category', 'sales')
                ->where('key', 'b2b_invoice_format')
                ->value('value');

            $template = is_string($templateSetting) && ! empty(trim($templateSetting))
                ? trim($templateSetting)
                : '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}';
        }

        if ($prefix === null) {
            $prefixSetting = $outlet->settings()
                ->where('category', 'sales')
                ->where('key', 'b2b_invoice_prefix')
                ->value('value');

            $prefix = is_string($prefixSetting) && ! empty(trim($prefixSetting))
                ? trim($prefixSetting)
                : 'INV';
        }

        $cleanPrefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9\-_]/', '', $prefix) ?: 'INV', 0, 10));

        $parsedWithTokens = $this->parseTemplate($template, $outlet, $date, $cleanPrefix);
        $seqPos = strpos($parsedWithTokens, '{SEQ');
        $searchPrefix = $seqPos !== false ? substr($parsedWithTokens, 0, $seqPos) : $parsedWithTokens;

        $lastInvoiceNumber = DB::table('transaction_invoices')
            ->join('transactions', 'transaction_invoices.transaction_id', '=', 'transactions.id')
            ->where('transactions.outlet_id', $outlet->id)
            ->where('transaction_invoices.invoice_number', 'like', $searchPrefix.'%')
            ->orderBy('transaction_invoices.invoice_number', 'desc')
            ->lockForUpdate()
            ->value('transaction_invoices.invoice_number');

        $sequence = 1;
        if ($lastInvoiceNumber && is_string($lastInvoiceNumber)) {
            $suffix = substr($lastInvoiceNumber, strlen($searchPrefix));
            if (preg_match('/^(\d+)/', $suffix, $seqMatches)) {
                $sequence = ((int) $seqMatches[1]) + 1;
            } elseif (preg_match('/(\d+)$/', $lastInvoiceNumber, $seqMatches)) {
                $sequence = ((int) $seqMatches[1]) + 1;
            }
        }

        return $this->render($template, $outlet, $date, $sequence, $cleanPrefix);
    }
}
