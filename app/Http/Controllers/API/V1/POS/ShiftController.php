<?php

namespace App\Http\Controllers\API\V1\POS;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\V1\POS\CloseShiftRequest;
use App\Http\Requests\API\V1\POS\OpenShiftRequest;
use App\Http\Requests\API\V1\POS\StoreCashLogRequest;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Sales\Transaction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ShiftController extends Controller
{
    public function __construct(
        protected ActivityLoggerInterface $auditLogger
    ) {}

    public function open(OpenShiftRequest $request)
    {
        $device = $request->user();
        $validated = $request->validated();

        $shiftId = $validated['shift_id'] ?? (string) Str::uuid();
        $openingCash = (float) $validated['opening_cash'];
        $expectedOpeningCash = array_key_exists('expected_opening_cash', $validated) && $validated['expected_opening_cash'] !== null
            ? (float) $validated['expected_opening_cash']
            : null;
        $openingDiscrepancy = $expectedOpeningCash !== null
            ? round($openingCash - $expectedOpeningCash, 4)
            : 0.0;
        $openedAt = ! empty($validated['opened_at']) ? Carbon::parse($validated['opened_at']) : now();

        $shift = Shift::find($shiftId) ?? new Shift;
        $isNew = ! $shift->exists;
        if ($isNew) {
            $shift->id = $shiftId;
            $shift->created_at = $openedAt;
        }

        $shift->fill([
            'outlet_id' => $device->outlet_id,
            'outlet_device_id' => $shift->outlet_device_id ?? $device->id,
            'user_id' => $validated['user_id'],
            'previous_shift_id' => $validated['previous_shift_id'] ?? $shift->previous_shift_id,
            'shift_number' => $isNew ? ('SH-'.$openedAt->format('YmdHis')) : $shift->shift_number,
            'opening_cash' => $openingCash,
            'expected_opening_cash' => $expectedOpeningCash,
            'opening_discrepancy' => $openingDiscrepancy,
            'opening_note' => $validated['opening_note'] ?? $shift->opening_note,
            'status' => 'open',
        ]);
        $shift->save();

        $this->auditLogger->log(
            module: AuditModuleEnum::POS->value,
            action: 'shift.opened',
            description: 'Buka shift kasir dengan modal awal Rp '.number_format((float) $shift->opening_cash, 0, ',', '.'),
            subject: $shift,
            causer: $shift->user,
            businessId: $shift->outlet?->business_id ?? $device->business_id,
            outletId: $shift->outlet_id,
            properties: [
                'shift_number' => $shift->shift_number,
                'opening_cash' => (float) $shift->opening_cash,
                'expected_opening_cash' => $shift->expected_opening_cash !== null ? (float) $shift->expected_opening_cash : null,
                'opening_discrepancy' => (float) $shift->opening_discrepancy,
                'previous_shift_id' => $shift->previous_shift_id,
            ]
        );

        return $this->successResponse($shift, 'Shift berhasil dibuka');
    }

    public function close(CloseShiftRequest $request)
    {
        $device = $request->user();
        $validated = $request->validated();

        $shiftQuery = Shift::where('outlet_id', $device->outlet_id);
        $shift = null;

        if (! empty($validated['shift_id'])) {
            $shift = (clone $shiftQuery)->where('id', $validated['shift_id'])->first();
        }

        // Fallback untuk shift lama yang pernah dibuat dengan UUID server berbeda
        if (! $shift) {
            $openFallbackQuery = (clone $shiftQuery)->where('status', 'open');
            if (! empty($validated['opened_at'])) {
                $openedAtRef = Carbon::parse($validated['opened_at']);
                $closedAtRef = ! empty($validated['closed_at']) ? Carbon::parse($validated['closed_at']) : now();
                $openFallbackQuery->whereBetween('created_at', [
                    $openedAtRef->copy()->subMinutes(15),
                    $closedAtRef->copy()->addMinutes(5),
                ]);
            }
            if (! empty($validated['user_id'])) {
                $shift = (clone $openFallbackQuery)
                    ->where('user_id', $validated['user_id'])
                    ->latest()
                    ->first();
            }
            if (! $shift && empty($validated['shift_id'])) {
                $shift = (clone $openFallbackQuery)->latest()->first();
            }
        }

        // Jika masih tidak ada (shift dibuka offline & ditutup langsung sebelum /open atau /sync sempat terkirim)
        if (! $shift && ! empty($validated['shift_id']) && ! empty($validated['user_id'])) {
            $openedAt = ! empty($validated['opened_at']) ? Carbon::parse($validated['opened_at']) : now();
            $openingCash = (float) ($validated['opening_cash'] ?? 0);
            $expectedOpeningCash = array_key_exists('expected_opening_cash', $validated) && $validated['expected_opening_cash'] !== null
                ? (float) $validated['expected_opening_cash']
                : null;

            $shift = new Shift;
            $shift->id = $validated['shift_id'];
            $shift->created_at = $openedAt;
            $shift->fill([
                'outlet_id' => $device->outlet_id,
                'outlet_device_id' => $device->id,
                'user_id' => $validated['user_id'],
                'previous_shift_id' => $validated['previous_shift_id'] ?? null,
                'shift_number' => 'SH-'.$openedAt->format('YmdHis'),
                'opening_cash' => $openingCash,
                'expected_opening_cash' => $expectedOpeningCash,
                'opening_discrepancy' => $expectedOpeningCash !== null ? round($openingCash - $expectedOpeningCash, 4) : 0.0,
                'opening_note' => $validated['opening_note'] ?? null,
                'status' => 'open',
            ]);
            $shift->save();
        }

        if (! $shift) {
            return $this->errorResponse('Tidak ada shift aktif', [], 404);
        }

        $closingCash = (float) ($validated['closing_cash'] ?? $validated['actual_cash'] ?? 0);
        $retainedCash = min($closingCash, max(0.0, (float) ($validated['retained_cash'] ?? 0)));
        if (
            ! array_key_exists('retained_cash', $validated)
            && array_key_exists('deposited_cash', $validated)
            && $validated['deposited_cash'] !== null
        ) {
            $depositedCash = min($closingCash, max(0.0, (float) $validated['deposited_cash']));
            $retainedCash = max(0.0, round($closingCash - $depositedCash, 4));
        } else {
            $depositedCash = max(0.0, round($closingCash - $retainedCash, 4));
        }

        $shift->update([
            'outlet_device_id' => $shift->outlet_device_id ?? $device->id,
            'closing_cash' => $closingCash,
            'retained_cash' => $retainedCash,
            'deposited_cash' => $depositedCash,
            'expected_cash' => array_key_exists('expected_cash', $validated) && $validated['expected_cash'] !== null
                ? (float) $validated['expected_cash']
                : $shift->expected_cash,
            'total_sales' => array_key_exists('total_sales', $validated) && $validated['total_sales'] !== null
                ? (float) $validated['total_sales']
                : $shift->total_sales,
            'closing_note' => $validated['closing_note'] ?? $shift->closing_note,
            'closed_at' => ! empty($validated['closed_at']) ? Carbon::parse($validated['closed_at']) : now(),
            'closed_by' => $validated['user_id'] ?? $shift->user_id,
            'status' => 'closed',
        ]);

        $this->auditLogger->log(
            module: AuditModuleEnum::POS->value,
            action: 'shift.closed',
            description: 'Tutup shift kasir dengan kas akhir Rp '.number_format((float) $shift->closing_cash, 0, ',', '.'),
            subject: $shift,
            causer: $shift->user,
            businessId: $shift->outlet?->business_id ?? $device->business_id,
            outletId: $shift->outlet_id,
            properties: [
                'shift_number' => $shift->shift_number,
                'closing_cash' => (float) $shift->closing_cash,
                'expected_cash' => (float) $shift->expected_cash,
                'retained_cash' => (float) $shift->retained_cash,
                'deposited_cash' => (float) $shift->deposited_cash,
                'closing_note' => $shift->closing_note,
            ]
        );

        return $this->successResponse($shift, 'Shift berhasil ditutup');
    }

    public function cashLog(StoreCashLogRequest $request)
    {
        $device = $request->user();

        $shift = Shift::where('outlet_id', $device->outlet_id)
            ->where('status', 'open')
            ->latest()
            ->first();

        if (! $shift) {
            return $this->errorResponse('Tidak ada shift aktif', [], 404);
        }

        $log = $shift->cashLogs()->create($request->validated());

        $this->auditLogger->log(
            module: AuditModuleEnum::POS->value,
            action: 'shift.cash_movement',
            description: "Mutasi kas kasir ({$log->type}) sebesar Rp ".number_format((float) $log->amount, 0, ',', '.'),
            subject: $shift,
            causer: $shift->user,
            businessId: $shift->outlet?->business_id ?? $device->business_id,
            outletId: $shift->outlet_id,
            properties: [
                'type' => $log->type,
                'amount' => (float) $log->amount,
                'note' => $log->note,
            ]
        );

        return $this->successResponse($log, 'Cash log berhasil ditambahkan');
    }

    public function sync(Request $request)
    {
        $device = $request->user();
        $payload = $request->validate([
            'shifts' => 'present|array',
            'shifts.*.id' => 'required|uuid',
            'shifts.*.user_id' => 'required|uuid',
            'shifts.*.previous_shift_id' => 'nullable|uuid',
            'shifts.*.shift_number' => 'nullable|string',
            'shifts.*.opening_cash' => 'numeric',
            'shifts.*.expected_opening_cash' => 'nullable|numeric',
            'shifts.*.opening_discrepancy' => 'nullable|numeric',
            'shifts.*.closing_cash' => 'nullable|numeric',
            'shifts.*.retained_cash' => 'nullable|numeric|min:0',
            'shifts.*.deposited_cash' => 'nullable|numeric|min:0',
            'shifts.*.expected_cash' => 'nullable|numeric',
            'shifts.*.total_sales' => 'nullable|numeric',
            'shifts.*.status' => 'required|string',
            'shifts.*.opening_note' => 'nullable|string|max:500',
            'shifts.*.closing_note' => 'nullable|string|max:500',
            'shifts.*.opened_at' => 'required|date',
            'shifts.*.closed_at' => 'nullable|date',
            'shifts.*.cash_logs' => 'nullable|array',
            'shifts.*.cash_logs.*.id' => 'required|uuid',
            'shifts.*.cash_logs.*.type' => 'required|string',
            'shifts.*.cash_logs.*.amount' => 'required|numeric',
            'shifts.*.cash_logs.*.note' => 'nullable|string',
            'shifts.*.cash_logs.*.created_at' => 'required|date',
        ]);

        DB::transaction(function () use ($device, $payload) {
            foreach ($payload['shifts'] ?? [] as $shiftData) {
                $openingCash = (float) ($shiftData['opening_cash'] ?? 0);
                $expectedOpeningCash = isset($shiftData['expected_opening_cash'])
                    ? (float) $shiftData['expected_opening_cash']
                    : null;
                $openingDiscrepancy = isset($shiftData['opening_discrepancy'])
                    ? (float) $shiftData['opening_discrepancy']
                    : ($expectedOpeningCash !== null ? round($openingCash - $expectedOpeningCash, 4) : 0.0);

                $closingCash = (float) ($shiftData['closing_cash'] ?? 0);
                $retainedCash = min($closingCash, max(0.0, (float) ($shiftData['retained_cash'] ?? 0)));
                $depositedCash = isset($shiftData['deposited_cash'])
                    ? max(0.0, (float) $shiftData['deposited_cash'])
                    : ($shiftData['status'] === 'closed' ? max(0.0, round($closingCash - $retainedCash, 4)) : 0.0);

                $openedAt = Carbon::parse($shiftData['opened_at']);
                $closedAt = ! empty($shiftData['closed_at']) ? Carbon::parse($shiftData['closed_at']) : null;

                $shift = Shift::find($shiftData['id']);

                // Jika tidak ditemukan berdasarkan UUID client tetapi ada shift 'open' legacy untuk sesi kasir yang sama,
                // migrasikan transaksi/cash_log-nya ke record client UUID dan tutup/hapus duplikat open lama agar tidak tertinggal 'open'.
                $mergedShiftNumber = null;
                if (! $shift && $shiftData['status'] === 'closed') {
                    $orphanOpen = Shift::where('outlet_id', $device->outlet_id)
                        ->where('user_id', $shiftData['user_id'])
                        ->where('status', 'open')
                        ->where('opening_cash', $openingCash)
                        ->whereBetween('created_at', [
                            $openedAt->copy()->subMinutes(15),
                            ($closedAt ?? now())->copy()->addMinutes(5),
                        ])
                        ->latest('created_at')
                        ->first();

                    if ($orphanOpen) {
                        $mergedShiftNumber = $orphanOpen->shift_number;

                        // Pastikan row target dibuat/disimpan dulu sebelum memindahkan FK transaksi & cash_logs
                        $shift = new Shift;
                        $shift->id = $shiftData['id'];
                        $shift->created_at = $orphanOpen->created_at ?? $openedAt;
                        $shift->fill([
                            'outlet_id' => $device->outlet_id,
                            'outlet_device_id' => $device->id,
                            'user_id' => $shiftData['user_id'],
                            'previous_shift_id' => $shiftData['previous_shift_id'] ?? $orphanOpen->previous_shift_id,
                            'shift_number' => $mergedShiftNumber,
                            'opening_cash' => $openingCash,
                            'expected_opening_cash' => $expectedOpeningCash ?? $orphanOpen->expected_opening_cash,
                            'opening_discrepancy' => $openingDiscrepancy,
                            'closing_cash' => $closingCash,
                            'retained_cash' => $retainedCash,
                            'deposited_cash' => $depositedCash,
                            'expected_cash' => $shiftData['expected_cash'] ?? 0,
                            'total_sales' => $shiftData['total_sales'] ?? 0,
                            'status' => $shiftData['status'],
                            'opening_note' => $shiftData['opening_note'] ?? $orphanOpen->opening_note,
                            'closing_note' => $shiftData['closing_note'] ?? null,
                            'closed_at' => $closedAt,
                        ]);
                        $shift->save();

                        Transaction::where('shift_id', $orphanOpen->id)->update(['shift_id' => $shift->id]);
                        ShiftCashLog::where('shift_id', $orphanOpen->id)->update(['shift_id' => $shift->id]);
                        $orphanOpen->delete();
                    }
                }

                if (! $shift) {
                    $shift = new Shift;
                    $shift->id = $shiftData['id'];
                    $shift->created_at = $openedAt;
                }

                $incomingShiftNumber = $shiftData['shift_number'] ?? null;
                $resolvedShiftNumber = ($shift->exists && str_starts_with((string) $shift->shift_number, 'SH-'))
                    ? $shift->shift_number
                    : ($mergedShiftNumber ?? (
                        (! empty($incomingShiftNumber) && ! is_numeric($incomingShiftNumber))
                            ? $incomingShiftNumber
                            : ('SH-'.$openedAt->format('YmdHis'))
                    ));

                $shift->fill([
                    'outlet_id' => $device->outlet_id,
                    'outlet_device_id' => $shift->outlet_device_id ?? $device->id,
                    'user_id' => $shiftData['user_id'],
                    'previous_shift_id' => $shiftData['previous_shift_id'] ?? null,
                    'shift_number' => $resolvedShiftNumber,
                    'opening_cash' => $openingCash,
                    'expected_opening_cash' => $expectedOpeningCash,
                    'opening_discrepancy' => $openingDiscrepancy,
                    'closing_cash' => $closingCash,
                    'retained_cash' => $retainedCash,
                    'deposited_cash' => $depositedCash,
                    'expected_cash' => $shiftData['expected_cash'] ?? 0,
                    'total_sales' => $shiftData['total_sales'] ?? 0,
                    'status' => $shiftData['status'],
                    'opening_note' => $shiftData['opening_note'] ?? null,
                    'closing_note' => $shiftData['closing_note'] ?? null,
                    'closed_at' => $closedAt,
                    'closed_by' => $shiftData['status'] === 'closed' ? ($shift->closed_by ?? $shiftData['user_id']) : null,
                ]);
                $shift->save();

                if (! empty($shiftData['cash_logs'])) {
                    foreach ($shiftData['cash_logs'] as $logData) {
                        $shift->cashLogs()->updateOrCreate(
                            ['id' => $logData['id']],
                            [
                                'type' => $logData['type'],
                                'amount' => $logData['amount'],
                                'description' => $logData['note'] ?? $logData['description'] ?? null,
                                'created_at' => $logData['created_at'],
                            ]
                        );
                    }
                }
            }
        });

        return $this->successResponse([], 'Sinkronisasi shift berhasil');
    }
}
