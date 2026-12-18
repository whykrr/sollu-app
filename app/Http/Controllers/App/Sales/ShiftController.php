<?php

namespace App\Http\Controllers\App\Sales;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Enums\DatePresetEnum;
use App\Enums\ShiftStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Sales\Shifts\ForceCloseShiftRequest;
use App\Http\Requests\App\Sales\Shifts\GetShiftRequest;
use App\Http\Resources\Sales\ShiftResource;
use App\Models\Sales\Shift;
use App\Services\App\Sales\ForceCloseShiftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use InvalidArgumentException;

class ShiftController extends Controller
{
    public function __construct(
        private readonly ForceCloseShiftService $forceCloseShiftService,
    ) {}

    public function index(GetShiftRequest $request)
    {
        $this->authorize('transaction.view');

        $filters = $request->validated();

        $dateRange = DatePresetEnum::resolveRange(
            $request->validated('preset'),
            $request->validated('start_date'),
            $request->validated('end_date')
        );
        $filters['start_date'] = $dateRange['start_date'];
        $filters['end_date'] = $dateRange['end_date'];
        $filters['preset'] = $dateRange['preset'];

        $shifts = Shift::with(['user:id,name', 'outlet:id,name', 'outletDevice:id,device_name,device_type'])
            ->filters($filters)
            ->sortable($request->validated('sort', 'created_at'), $request->validated('direction', 'desc'))
            ->paginate($request->validated('perpage', 15))
            ->appends($request->query());

        return Inertia::render('Transactions/Shifts/Index', [
            'shifts' => $shifts,
            'filters' => $filters,
        ]);
    }

    public function show(Shift $shift, Request $request)
    {
        $this->authorize('transaction.view');

        $user = Auth::user();
        if ($shift->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $shift->load([
            'user:id,name,email',
            'outlet:id,name',
            'outletDevice:id,device_name,device_type',
            'closedBy:id,name',
            'previousShift:id,shift_number,retained_cash,closed_at',
            'cashLogs' => fn ($query) => $query->with('user:id,name')->orderBy('created_at'),
        ]);

        $statusVal = $shift->status instanceof \BackedEnum ? $shift->status->value : (string) $shift->status;
        $liveSummary = $statusVal === ShiftStatus::Open->value
            ? $this->forceCloseShiftService->calculateLiveSummary($shift)
            : null;
        $paymentBreakdown = $liveSummary['payment_breakdown']
            ?? $this->forceCloseShiftService->getPaymentBreakdown($shift);

        if ($liveSummary !== null) {
            $shift->setAttribute('live_summary', $liveSummary);
        }
        $cashierBreakdown = $this->forceCloseShiftService->getCashierBreakdown($shift);
        $shift->setAttribute('payment_breakdown', $paymentBreakdown);
        $shift->setAttribute('cashier_breakdown', $cashierBreakdown);

        if ($request->wantsJson()) {
            return new ShiftResource($shift);
        }

        return Inertia::render('Transactions/Shifts/Show', [
            'shift' => $shift,
            'liveSummary' => $liveSummary,
            'cashierBreakdown' => $cashierBreakdown,
        ]);
    }

    public function forceClose(ForceCloseShiftRequest $request, Shift $shift): RedirectResponse
    {
        $user = $request->user();
        if ($shift->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        try {
            $this->forceCloseShiftService->forceClose($shift, $user, $request->validated());
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                $e->getMessage()
            );
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Shift berhasil ditutup paksa.'
        );
    }
}
