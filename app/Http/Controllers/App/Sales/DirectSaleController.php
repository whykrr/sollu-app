<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Sales;

use App\Constants\AuthorizationMessage;
use App\Enums\DatePresetEnum;
use App\Enums\SalesChannelEnum;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Sales\DirectSales\GetDirectSaleRequest;
use App\Models\Sales\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class DirectSaleController extends Controller
{
    /**
     * Display a listing of direct sales (POS) transactions.
     */
    public function index(GetDirectSaleRequest $request): InertiaResponse|JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $effectiveOutletId = SelectedOutlet::resolveEffectiveOutletId(
            $user,
            $validated['outlet_id'] ?? $validated['outlet'] ?? null
        );

        $dateRange = DatePresetEnum::resolveRange(
            $validated['preset'] ?? null,
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null
        );

        $filters = [
            ...$validated,
            'outlet' => $effectiveOutletId,
            'outlet_id' => $effectiveOutletId,
            'start_date' => $dateRange['start_date'],
            'end_date' => $dateRange['end_date'],
            'preset' => $dateRange['preset'],
        ];

        $sort = $validated['sort'] ?? 'created_at';
        $direction = $validated['direction'] ?? 'desc';
        $perPage = (int) ($validated['perpage'] ?? $validated['per_page'] ?? 15);

        $accessibleOutlets = SelectedOutlet::make($user)->getAccessibleOutletsList();
        $accessibleOutletIds = array_values(array_filter(array_map(
            fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item->id,
            $accessibleOutlets
        )));

        $scopeFilters = Arr::except($filters, ['channel', 'search']);

        $query = Transaction::query()
            ->select([
                'id',
                'outlet_id',
                'customer_id',
                'shift_id',
                'created_by',
                'channel',
                'type',
                'transaction_number',
                'transaction_date',
                'total',
                'total_paid',
                'status',
                'payment_status',
                'created_at',
            ])
            ->where('channel', SalesChannelEnum::POS->value)
            ->when(
                $effectiveOutletId !== null,
                fn (Builder $q) => $q->where('outlet_id', $effectiveOutletId),
                fn (Builder $q) => $q->whereIn('outlet_id', $accessibleOutletIds)
            )
            ->with([
                'customer:id,name,phone,email',
                'outlet:id,name',
                'creator:id,name',
                'shift:id,user_id,shift_number',
                'shift.user:id,name',
            ])
            ->filters($scopeFilters)
            ->when(
                $filters['search'] ?? null,
                function (Builder $q, $search) {
                    $search = trim((string) $search);
                    $q->where(function (Builder $sub) use ($search) {
                        $sub->whereLike('transaction_number', "%{$search}%")
                            ->orWhereHas('customer', fn (Builder $cust) => $cust->whereLike('name', "%{$search}%"))
                            ->orWhereHas('creator', fn (Builder $creator) => $creator->whereLike('name', "%{$search}%"))
                            ->orWhereHas('shift.user', fn (Builder $cashier) => $cashier->whereLike('name', "%{$search}%"));
                    });
                }
            )
            ->sortable($sort, $direction);

        $transactions = $query
            ->paginate($perPage)
            ->withQueryString();

        if ($request->wantsJson()) {
            return Response::json($transactions);
        }

        return Inertia::render('Transactions/DirectSales/Index', [
            'transactions' => $transactions,
            'filters' => $filters,
            'params' => $filters,
            'outlets' => $accessibleOutlets,
        ]);
    }

    /**
     * Display the specified direct sale (POS) transaction details.
     */
    public function show(Request $request, Transaction $transaction): JsonResponse
    {
        $user = $request->user();
        if ($transaction->outlet?->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $channel = $transaction->channel instanceof SalesChannelEnum
            ? $transaction->channel->value
            : (string) $transaction->channel;

        if ($channel !== SalesChannelEnum::POS->value) {
            abort(404);
        }

        $transaction->load([
            'items.product',
            'items.productItem',
            'payments.paymentMethod',
            'shift:id,user_id,shift_number',
            'shift.user:id,name',
            'outlet:id,name,business_id',
            'customer:id,name,phone,email',
            'creator:id,name',
            'voidedBy:id,name',
            'promos',
        ]);

        return Response::json([
            'data' => $transaction,
        ]);
    }
}
