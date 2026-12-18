<?php

namespace App\Http\Resources\Sales;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'business_id' => $this->business_id,
            'outlet_id' => $this->outlet_id,
            'customer_id' => $this->customer_id,
            'transaction_number' => $this->transaction_number,
            'channel' => $this->channel,
            'type' => $this->type,
            'transaction_date' => $this->transaction_date,
            'due_date' => $this->invoice ? $this->invoice->due_date : null,
            'payment_term' => $this->invoice ? $this->invoice->payment_term : 'tunai',
            'invoice_number' => $this->invoice ? $this->invoice->invoice_number : null,
            'status' => $this->status,
            'subtotal' => (float) $this->subtotal,
            'shipping_fee' => (float) $this->shipping_fee,
            'tax_amount' => (float) $this->tax_amount,
            'service_charge_amount' => (float) $this->service_charge_amount,
            'discount_amount' => (float) $this->discount_amount,
            'promo_code' => $this->promo_code,
            'total' => (float) $this->total,
            'total_paid' => (float) ($this->total_paid ?? $this->paid_amount ?? 0),
            'paid_amount' => (float) ($this->total_paid ?? $this->paid_amount ?? 0),
            'balance_due' => (float) ($this->balance_due ?? max(0, (float) $this->total - (float) ($this->total_paid ?? $this->paid_amount ?? 0))),
            'payment_status' => is_object($this->payment_status) ? $this->payment_status->value : $this->payment_status,
            'notes' => $this->notes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            // Relationships
            'cashier_name' => $this->creator?->name ?? $this->shift?->user?->name ?? '-',
            'shift_opener_name' => $this->shift?->user?->name ?? null,
            'created_by_name' => $this->creator?->name ?? null,
            'creator' => $this->whenLoaded('creator', function () {
                return $this->creator ? [
                    'id' => $this->creator->id,
                    'name' => $this->creator->name,
                ] : null;
            }),
            'shift' => $this->whenLoaded('shift', function () {
                return $this->shift ? [
                    'id' => $this->shift->id,
                    'user' => $this->shift->user ? [
                        'id' => $this->shift->user->id,
                        'name' => $this->shift->user->name,
                    ] : null,
                ] : null;
            }),
            'outlet' => $this->whenLoaded('outlet', function () {
                return [
                    'id' => $this->outlet->id,
                    'name' => $this->outlet->name,
                ];
            }),
            'customer' => $this->whenLoaded('customer', function () {
                return [
                    'id' => $this->customer->id,
                    'name' => $this->customer->name,
                    'phone' => $this->customer->phone,
                    'email' => $this->customer->email,
                ];
            }),
            'items' => $this->whenLoaded('items', function () {
                return $this->items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product_name,
                        'sku' => $item->sku,
                        'price' => (float) $item->price,
                        'qty' => (float) $item->qty,
                        'qty_formatted' => $item->qty_formatted ?? $item->qty,
                        'discount_amount' => (float) $item->discount_amount,
                        'subtotal' => (float) $item->subtotal,
                        'modifiers' => $item->modifiers,
                        'metadata' => $item->metadata,
                    ];
                });
            }),
            'invoice' => $this->whenLoaded('invoice', function () {
                return $this->invoice ? [
                    'id' => $this->invoice->id,
                    'invoice_number' => $this->invoice->invoice_number,
                    'invoice_date' => $this->invoice->invoice_date?->format('Y-m-d'),
                    'due_date' => $this->invoice->due_date?->format('Y-m-d'),
                    'payment_term' => is_object($this->invoice->payment_term) ? $this->invoice->payment_term->value : $this->invoice->payment_term,
                    'payment_term_code' => $this->invoice->payment_term_code,
                    'status' => is_object($this->invoice->status) ? $this->invoice->status->value : $this->invoice->status,
                ] : null;
            }),
            'payments' => $this->whenLoaded('payments', function () {
                return $this->payments->map(function ($payment) {
                    return [
                        'id' => $payment->id,
                        'payment_method_id' => $payment->payment_method_id,
                        'amount' => (float) $payment->amount,
                        'change_amount' => (float) ($payment->change_amount ?? 0),
                        'payment_reference' => $payment->payment_reference,
                        'payment_date' => $payment->payment_date ?? $payment->created_at,
                        'notes' => $payment->notes,
                        'created_at' => $payment->created_at,
                        'payment_method' => ($payment->relationLoaded('paymentMethod') && $payment->paymentMethod) ? [
                            'id' => $payment->paymentMethod->id,
                            'name' => $payment->paymentMethod->name,
                            'type' => $payment->paymentMethod->type,
                        ] : null,
                    ];
                });
            }),
        ];
    }
}
