<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Enums\ShiftStatus;
use App\Models\OutletDevice;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Sales\TransactionPayment;
use App\Models\Sales\TransactionPromo;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PosShiftRecoveryService
{
    /**
     * Find the currently open shift owned by the authenticated POS device.
     * Includes a narrow pre-migration legacy fallback ONLY when the outlet has at most 1 device.
     */
    public function findOpenShiftForDevice(OutletDevice $device): ?Shift
    {
        $shift = Shift::query()
            ->where('outlet_id', $device->outlet_id)
            ->where('outlet_device_id', $device->id)
            ->where('status', ShiftStatus::Open->value)
            ->latest('created_at')
            ->first();

        if ($shift) {
            return $shift;
        }

        $deviceCount = OutletDevice::where('outlet_id', $device->outlet_id)->count();
        if ($deviceCount <= 1) {
            return Shift::query()
                ->where('outlet_id', $device->outlet_id)
                ->whereNull('outlet_device_id')
                ->where('status', ShiftStatus::Open->value)
                ->latest('created_at')
                ->first();
        }

        return null;
    }

    /**
     * Build a complete recovery payload for the device's open shift,
     * including cash logs and all transactions (items, modifiers, payments, promos).
     *
     * @return array<string, mixed>|null
     */
    public function resolveActiveShiftPayload(OutletDevice $device): ?array
    {
        $shift = $this->findOpenShiftForDevice($device);
        if (! $shift) {
            return null;
        }

        $shift->load([
            'user:id,name',
            'outletDevice:id,device_name',
            'cashLogs' => fn ($query) => $query->orderBy('created_at'),
        ]);

        $transactions = Transaction::with(['items', 'payments', 'promos'])
            ->where('outlet_id', $device->outlet_id)
            ->where('shift_id', $shift->id)
            ->orderBy('transaction_date')
            ->get();

        return $this->serializeShift($shift, $device, $shift->cashLogs, $transactions);
    }

    /**
     * Resolve the latest closed shift for carry-over opening cash reference.
     *
     * @return array<string, mixed>|null
     */
    public function resolveLastClosedShiftPayload(OutletDevice $device): ?array
    {
        $shift = Shift::query()
            ->with(['user:id,name', 'outletDevice:id,device_name'])
            ->where('outlet_id', $device->outlet_id)
            ->where('outlet_device_id', $device->id)
            ->where('status', ShiftStatus::Closed->value)
            ->orderByDesc('closed_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $shift) {
            $shift = Shift::query()
                ->with(['user:id,name', 'outletDevice:id,device_name'])
                ->where('outlet_id', $device->outlet_id)
                ->where('status', ShiftStatus::Closed->value)
                ->orderByDesc('closed_at')
                ->orderByDesc('created_at')
                ->first();
        }

        if (! $shift) {
            return null;
        }

        return $this->serializeShift($shift, $device);
    }

    /**
     * Resolve shifts for this device mutated after the delta cursor (e.g. Backoffice Force Close).
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolveUpdatedShiftsSince(OutletDevice $device, Carbon $since): array
    {
        $shifts = Shift::query()
            ->with(['user:id,name', 'outletDevice:id,device_name'])
            ->where('outlet_id', $device->outlet_id)
            ->where('outlet_device_id', $device->id)
            ->where('updated_at', '>', $since)
            ->orderBy('created_at')
            ->get();

        if ($shifts->isEmpty()) {
            return [];
        }

        return $shifts->map(fn (Shift $shift): array => $this->serializeShift($shift, $device))->values()->all();
    }

    /**
     * @param  Collection<int, ShiftCashLog>|null  $cashLogs
     * @param  Collection<int, Transaction>|null  $transactions
     * @return array<string, mixed>
     */
    private function serializeShift(
        Shift $shift,
        OutletDevice $device,
        ?Collection $cashLogs = null,
        ?Collection $transactions = null
    ): array {
        $statusValue = $shift->status instanceof \BackedEnum
            ? (string) $shift->status->value
            : (string) $shift->status;

        $payload = [
            'id' => $shift->id,
            'outlet_id' => $shift->outlet_id,
            'outlet_device_id' => $shift->outlet_device_id ?? $device->id,
            'outlet_device_name' => $shift->outletDevice?->device_name ?? $device->device_name,
            'user_id' => $shift->user_id,
            'user_name' => $shift->user?->name,
            'closed_by' => $shift->closed_by,
            'previous_shift_id' => $shift->previous_shift_id,
            'shift_number' => $shift->shift_number,
            'opening_cash' => (float) ($shift->opening_cash ?? 0),
            'expected_opening_cash' => $shift->expected_opening_cash !== null ? (float) $shift->expected_opening_cash : null,
            'opening_discrepancy' => (float) ($shift->opening_discrepancy ?? 0),
            'closing_cash' => $shift->closing_cash !== null ? (float) $shift->closing_cash : null,
            'retained_cash' => (float) ($shift->retained_cash ?? 0),
            'deposited_cash' => (float) ($shift->deposited_cash ?? 0),
            'expected_cash' => $shift->expected_cash !== null ? (float) $shift->expected_cash : null,
            'total_sales' => $shift->total_sales !== null ? (float) $shift->total_sales : null,
            'status' => $statusValue,
            'opening_note' => $shift->opening_note,
            'closing_note' => $shift->closing_note,
            'opened_at' => $shift->created_at?->toIso8601String(),
            'closed_at' => $shift->closed_at?->toIso8601String(),
            'updated_at' => $shift->updated_at?->toIso8601String(),
        ];

        if ($cashLogs !== null) {
            $payload['cash_logs'] = $cashLogs->map(static function (ShiftCashLog $log): array {
                $typeValue = $log->type instanceof \BackedEnum
                    ? (string) $log->type->value
                    : (string) $log->type;

                return [
                    'id' => $log->id,
                    'shift_id' => $log->shift_id,
                    'type' => $typeValue,
                    'amount' => (float) $log->amount,
                    'note' => $log->description,
                    'description' => $log->description,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })->values()->all();
        }

        if ($transactions !== null) {
            $payload['transactions'] = $transactions->map(static function (Transaction $tx): array {
                $channelVal = $tx->channel instanceof \BackedEnum ? (string) $tx->channel->value : (string) $tx->channel;
                $typeVal = $tx->type instanceof \BackedEnum ? (string) $tx->type->value : (string) $tx->type;
                $payStatusVal = $tx->payment_status instanceof \BackedEnum ? (string) $tx->payment_status->value : (string) $tx->payment_status;
                $statusVal = $tx->status instanceof \BackedEnum ? (string) $tx->status->value : (string) $tx->status;

                return [
                    'id' => $tx->id,
                    'outlet_id' => $tx->outlet_id,
                    'shift_id' => $tx->shift_id,
                    'customer_id' => $tx->customer_id,
                    'cashier_id' => $tx->cashier_id ?? $tx->created_by,
                    'channel' => $channelVal,
                    'type' => $typeVal,
                    'transaction_number' => $tx->transaction_number,
                    'subtotal' => (float) ($tx->subtotal ?? 0),
                    'discount_amount' => (float) ($tx->discount_amount ?? 0),
                    'discount_type' => $tx->discount_type,
                    'discount_value' => $tx->discount_value !== null ? (float) $tx->discount_value : null,
                    'promo_name' => $tx->promo_name,
                    'tax_amount' => (float) ($tx->tax_amount ?? 0),
                    'service_charge_amount' => (float) ($tx->service_charge_amount ?? 0),
                    'shipping_fee' => (float) ($tx->shipping_fee ?? 0),
                    'total' => (float) ($tx->total ?? 0),
                    'payment_status' => $payStatusVal,
                    'status' => $statusVal,
                    'notes' => $tx->notes,
                    'offline_id' => $tx->offline_id ?? $tx->id,
                    'created_at' => ($tx->transaction_date ?? $tx->created_at)?->toIso8601String(),
                    'updated_at' => $tx->updated_at?->toIso8601String(),
                    'items' => $tx->items->map(static function (TransactionItem $item): array {
                        $modifiers = is_array($item->modifiers) ? $item->modifiers : [];

                        return [
                            'id' => $item->id,
                            'transaction_id' => $item->transaction_id,
                            'product_id' => $item->product_id,
                            'product_item_id' => $item->product_item_id,
                            'inventory_item_id' => $item->inventory_item_id,
                            'product_name' => $item->product_name,
                            'price' => (float) ($item->price ?? 0),
                            'qty' => (float) ($item->qty ?? 1),
                            'discount_amount' => (float) ($item->discount_amount ?? 0),
                            'subtotal' => (float) ($item->subtotal ?? 0),
                            'promo_name' => $item->promo_name,
                            'notes' => $item->notes,
                            'metadata' => $item->metadata,
                            'created_at' => $item->created_at?->toIso8601String(),
                            'modifiers' => array_values(array_map(static function (mixed $mod): array {
                                $modArr = is_array($mod) ? $mod : [];

                                return [
                                    'modifier_option_id' => $modArr['modifier_option_id'] ?? null,
                                    'modifier_name' => (string) ($modArr['modifier_name'] ?? 'Modifier'),
                                    'price' => (float) ($modArr['price'] ?? 0),
                                    'qty' => (float) ($modArr['qty'] ?? 1),
                                ];
                            }, $modifiers)),
                        ];
                    })->values()->all(),
                    'payments' => $tx->payments->map(static function (TransactionPayment $payment): array {
                        return [
                            'id' => $payment->id,
                            'transaction_id' => $payment->transaction_id,
                            'payment_method_id' => $payment->payment_method_id,
                            'amount' => (float) ($payment->amount ?? 0),
                            'change_amount' => (float) ($payment->change_amount ?? 0),
                            'payment_reference' => $payment->payment_reference,
                            'paid_at' => ($payment->payment_date ?? $payment->created_at)?->toIso8601String(),
                        ];
                    })->values()->all(),
                    'promos' => $tx->promos->map(static function (TransactionPromo $promo): array {
                        return [
                            'id' => $promo->id,
                            'transaction_id' => $promo->transaction_id,
                            'promo_id' => $promo->promo_id,
                            'promo_name' => $promo->promo_name,
                            'discount_type' => $promo->discount_type ?? 'fixed',
                            'discount_value' => (float) ($promo->discount_value ?? 0),
                            'discount_amount' => (float) ($promo->discount_amount ?? 0),
                            'created_at' => $promo->created_at?->toIso8601String(),
                        ];
                    })->values()->all(),
                ];
            })->values()->all();
        }

        return $payload;
    }
}
