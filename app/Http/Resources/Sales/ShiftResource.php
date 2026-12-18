<?php

namespace App\Http\Resources\Sales;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShiftResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $openingCash = (float) ($this->opening_cash ?? 0);
        $expectedOpeningCash = $this->expected_opening_cash !== null ? (float) $this->expected_opening_cash : null;
        $openingDiscrepancy = (float) ($this->opening_discrepancy ?? 0);
        $closingCash = (float) ($this->closing_cash ?? 0);
        $retainedCash = (float) ($this->retained_cash ?? 0);
        $depositedCash = (float) ($this->deposited_cash ?? 0);
        $expectedCash = (float) ($this->expected_cash ?? 0);
        $totalSales = (float) ($this->total_sales ?? 0);

        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'outlet_device_id' => $this->outlet_device_id,
            'user_id' => $this->user_id,
            'closed_by' => $this->closed_by,
            'is_force_closed' => (bool) ($this->is_force_closed ?? false),
            'force_closed_reason' => $this->force_closed_reason,
            'previous_shift_id' => $this->previous_shift_id,
            'shift_number' => $this->shift_number,
            'opening_cash' => $openingCash,
            'expected_opening_cash' => $expectedOpeningCash,
            'opening_discrepancy' => $openingDiscrepancy,
            'closing_cash' => $closingCash,
            'retained_cash' => $retainedCash,
            'deposited_cash' => $depositedCash,
            'expected_cash' => $expectedCash,
            'discrepancy' => $closingCash - $expectedCash,
            'total_sales' => $totalSales,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'opening_note' => $this->opening_note,
            'closing_note' => $this->closing_note,
            'live_summary' => $this->live_summary,
            'payment_breakdown' => $this->payment_breakdown ?? [],
            'cashier_breakdown' => $this->cashier_breakdown ?? [],
            'created_at' => $this->created_at,
            'closed_at' => $this->closed_at,
            'updated_at' => $this->updated_at,

            // Relationships
            'outlet_device' => $this->whenLoaded('outletDevice', function () {
                return [
                    'id' => $this->outletDevice->id,
                    'device_name' => $this->outletDevice->device_name,
                    'device_type' => $this->outletDevice->device_type instanceof \BackedEnum
                        ? $this->outletDevice->device_type->value
                        : $this->outletDevice->device_type,
                ];
            }),
            'closed_by_user' => $this->whenLoaded('closedBy', function () {
                return [
                    'id' => $this->closedBy->id,
                    'name' => $this->closedBy->name,
                ];
            }),
            'previous_shift' => $this->whenLoaded('previousShift', function () {
                return [
                    'id' => $this->previousShift->id,
                    'shift_number' => $this->previousShift->shift_number,
                    'retained_cash' => (float) ($this->previousShift->retained_cash ?? 0),
                    'closed_at' => $this->previousShift->closed_at,
                ];
            }),
            'user' => $this->whenLoaded('user', function () {
                return [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'email' => $this->user->email,
                ];
            }),
            'outlet' => $this->whenLoaded('outlet', function () {
                return [
                    'id' => $this->outlet->id,
                    'name' => $this->outlet->name,
                ];
            }),
            'cash_logs' => $this->whenLoaded('cashLogs', function () {
                return $this->cashLogs->map(function ($log) {
                    return [
                        'id' => $log->id,
                        'shift_id' => $log->shift_id,
                        'user_id' => $log->user_id,
                        'user' => ($log->relationLoaded('user') && $log->user) ? [
                            'id' => $log->user->id,
                            'name' => $log->user->name,
                        ] : null,
                        'type' => $log->type instanceof \BackedEnum ? $log->type->value : $log->type,
                        'amount' => (float) $log->amount,
                        'description' => $log->description,
                        'created_at' => $log->created_at,
                    ];
                });
            }),
        ];
    }
}
