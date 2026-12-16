<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Transactions;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\DatePresetEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\ShiftStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Transactions\CashFlows\GetCashTransactionRequest;
use App\Http\Requests\App\Transactions\CashFlows\RejectCashTransactionRequest;
use App\Http\Requests\App\Transactions\CashFlows\StoreCashTransactionRequest;
use App\Http\Requests\App\Transactions\CashFlows\UpdateCashTransactionRequest;
use App\Http\Requests\App\Transactions\CashFlows\VoidCashTransactionRequest;
use App\Jobs\Transactions\ExportCashTransactionsJob;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\Sales\Shift;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use App\Services\App\CashFlow\ApproveRejectCashTransactionService;
use App\Services\App\CashFlow\CashCategoryService;
use App\Services\App\CashFlow\CashFlowSettingResolver;
use App\Services\App\CashFlow\CashVoucherPdfService;
use App\Services\App\CashFlow\CreateCashTransactionService;
use App\Services\App\CashFlow\ShiftCashFlowBridgeService;
use App\Services\App\CashFlow\UpdateCashTransactionService;
use App\Services\App\CashFlow\VoidCashTransactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class CashFlowController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        private readonly ShiftCashFlowBridgeService $bridgeService,
        private readonly CashCategoryService $categoryService,
        private readonly CashFlowSettingResolver $settingResolver,
        private readonly CreateCashTransactionService $createService,
        private readonly UpdateCashTransactionService $updateService,
        private readonly ApproveRejectCashTransactionService $approveRejectService,
        private readonly VoidCashTransactionService $voidService,
        private readonly CashVoucherPdfService $pdfService,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    public function index(GetCashTransactionRequest $request): InertiaResponse|JsonResponse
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

        $allowedSorts = ['transaction_date', 'reference_number', 'amount', 'type', 'status', 'created_at'];
        $sort = in_array($validated['sort'] ?? '', $allowedSorts, true) ? $validated['sort'] : 'transaction_date';
        $direction = ($validated['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $perPage = (int) ($validated['perpage'] ?? $validated['per_page'] ?? 15);

        $accessibleOutlets = SelectedOutlet::make($user)->getAccessibleOutletsList();
        $accessibleOutletIds = array_values(array_filter(array_map(
            fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item->id,
            $accessibleOutlets
        )));
        $targetOutletIds = $effectiveOutletId !== null ? [$effectiveOutletId] : $accessibleOutletIds;

        $summary = $this->bridgeService->getSummary($user->business_id, $targetOutletIds, $filters);

        $entries = $this->bridgeService
            ->paginateLedger($user->business_id, $targetOutletIds, $filters, $sort, $direction, $perPage);

        $entries->getCollection()->transform(function ($row) {
            $row->amount = (float) $row->amount;
            $row->requires_approval = (bool) $row->requires_approval;
            $row->attachment_url = ! empty($row->attachment_path)
                ? Storage::disk('public')->url((string) $row->attachment_path)
                : null;

            return $row;
        });

        $categories = $this->categoryService->listForBusiness($user->business_id, $user->id, onlyActive: true);

        if ($request->wantsJson()) {
            return Response::json([
                'summary' => $summary,
                'entries' => $entries,
                'categories' => $categories,
            ]);
        }

        return Inertia::render('Transactions/CashFlows/Index', [
            'entries' => $entries,
            'summary' => $summary,
            'categories' => $categories,
            'filters' => $filters,
            'params' => $filters,
            'outlets' => $accessibleOutlets,
        ]);
    }

    public function formOptions(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user?->can('cash_flow.view')) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $outletId = $request->input('outlet_id')
            ?? SelectedOutlet::resolveEffectiveOutletId($user)
            ?? Outlet::where('business_id', $user->business_id)->where('is_active', true)->value('id');

        $outlet = $outletId
            ? Outlet::where('business_id', $user->business_id)->select(['id', 'business_id', 'name'])->find($outletId)
            : null;

        $categories = $this->categoryService->listForBusiness($user->business_id, $user->id, onlyActive: true);

        $paymentMethods = $outlet
            ? PaymentMethod::where('business_id', $user->business_id)
                ->activeForOutlet($outlet->id)
                ->orderedByIndustryStandard()
                ->select(['id', 'name', 'type', 'is_system'])
                ->get()
            : collect();

        $settings = $outlet ? $this->settingResolver->resolve($outlet) : null;

        $openShifts = ($outlet && ($settings['allow_link_to_active_shift'] ?? false))
            ? Shift::where('outlet_id', $outlet->id)
                ->where('status', ShiftStatus::Open->value)
                ->with('user:id,name')
                ->select(['id', 'outlet_id', 'user_id', 'shift_number', 'created_at'])
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (Shift $s) => [
                    'id' => $s->id,
                    'shift_number' => $s->shift_number,
                    'cashier_name' => $s->user?->name ?? 'Kasir',
                ])
            : collect();

        return Response::json([
            'data' => [
                'categories' => $categories,
                'payment_methods' => $paymentMethods,
                'open_shifts' => $openShifts,
                'settings' => $settings,
            ],
        ]);
    }

    public function show(Request $request, CashTransaction $cashTransaction): JsonResponse
    {
        $user = $request->user();
        if ($cashTransaction->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        $cashTransaction->load([
            'category:id,name,type,code',
            'paymentMethod:id,name,type',
            'outlet:id,name',
            'shift:id,shift_number,status,user_id',
        ]);

        // Batch all user relations (shift.user, creator, approver, rejector, voider) into 1 query
        $userIds = array_values(array_unique(array_filter([
            $cashTransaction->shift?->user_id,
            $cashTransaction->created_by,
            $cashTransaction->approved_by,
            $cashTransaction->rejected_by,
            $cashTransaction->voided_by,
        ])));

        $users = empty($userIds)
            ? collect()
            : User::query()->whereIn('id', $userIds)->select(['id', 'name'])->get()->keyBy('id');

        if ($cashTransaction->shift) {
            $cashTransaction->shift->setRelation(
                'user',
                $cashTransaction->shift->user_id ? $users->get($cashTransaction->shift->user_id) : null
            );
        }
        $cashTransaction->setRelation('creator', $cashTransaction->created_by ? $users->get($cashTransaction->created_by) : null);
        $cashTransaction->setRelation('approver', $cashTransaction->approved_by ? $users->get($cashTransaction->approved_by) : null);
        $cashTransaction->setRelation('rejector', $cashTransaction->rejected_by ? $users->get($cashTransaction->rejected_by) : null);
        $cashTransaction->setRelation('voider', $cashTransaction->voided_by ? $users->get($cashTransaction->voided_by) : null);

        return Response::json([
            'data' => $cashTransaction,
        ]);
    }

    public function store(StoreCashTransactionRequest $request): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        if (($data['action'] ?? 'post') === 'draft') {
            $data['action'] = 'post';
        }

        $cashTx = $this->createService->execute(
            $data,
            $request->user(),
            $request->file('attachment'),
            loadRelations: $request->wantsJson(),
        );
        $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::CashFlow);

        $message = match ($cashTx->status) {
            CashFlowStatusEnum::Draft => 'Draf transaksi kas berhasil disimpan.',
            CashFlowStatusEnum::PendingApproval => 'Transaksi kas berhasil diajukan untuk persetujuan.',
            default => 'Transaksi kas berhasil dicatat.',
        };

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $cashTx,
            ], 201);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function update(UpdateCashTransactionRequest $request, CashTransaction $cashTransaction): JsonResponse|RedirectResponse
    {
        $updated = $this->updateService->execute(
            $cashTransaction,
            $request->validated(),
            $request->user(),
            $request->file('attachment'),
            loadRelations: $request->wantsJson(),
        );

        $message = match ($updated->status) {
            CashFlowStatusEnum::PendingApproval => 'Transaksi kas berhasil diajukan untuk persetujuan.',
            CashFlowStatusEnum::Posted => 'Transaksi kas berhasil diposting.',
            default => 'Draf transaksi kas berhasil diperbarui.',
        };

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $updated,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function destroy(Request $request, CashTransaction $cashTransaction): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if (! $user?->can('cash_flow.delete')) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        if ($cashTransaction->business_id !== $user->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        if ($cashTransaction->status !== CashFlowStatusEnum::Draft) {
            abort(422, 'Hanya transaksi kas berstatus Draf yang dapat dihapus.');
        }

        if ($cashTransaction->attachment_path) {
            Storage::disk('public')->delete($cashTransaction->attachment_path);
        }

        $ref = $cashTransaction->reference_number;
        $outletId = $cashTransaction->outlet_id;
        $cashTransaction->delete();

        $this->auditLogger->log(
            module: AuditModuleEnum::POS->value,
            action: 'cash_flow.draft_deleted',
            description: "Draf transaksi kas {$ref} dihapus oleh {$user->name}.",
            subject: null,
            causer: $user,
            businessId: $user->business_id,
            outletId: $outletId,
        );

        if ($request->wantsJson()) {
            return Response::json(['message' => ResourceMessage::DELETE_SUCCESS]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, ResourceMessage::DELETE_SUCCESS);
    }

    public function approve(Request $request, CashTransaction $cashTransaction): JsonResponse|RedirectResponse
    {
        $approved = $this->approveRejectService->approve(
            $cashTransaction,
            $request->user(),
            loadRelations: $request->wantsJson(),
        );
        $message = 'Transaksi kas berhasil disetujui dan tercatat.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $approved,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function reject(RejectCashTransactionRequest $request, CashTransaction $cashTransaction): JsonResponse|RedirectResponse
    {
        $rejected = $this->approveRejectService->reject(
            $cashTransaction,
            $request->user(),
            (string) $request->validated('reason'),
            loadRelations: $request->wantsJson(),
        );
        $message = 'Pengajuan transaksi kas telah ditolak.';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $rejected,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function void(VoidCashTransactionRequest $request, CashTransaction $cashTransaction): JsonResponse|RedirectResponse
    {
        $voided = $this->voidService->execute(
            $cashTransaction,
            $request->user(),
            (string) $request->validated('reason'),
            loadRelations: $request->wantsJson(),
        );
        $message = 'Transaksi kas berhasil dibatalkan (Void).';

        if ($request->wantsJson()) {
            return Response::json([
                'message' => $message,
                'data' => $voided,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function downloadVoucherPdf(Request $request, CashTransaction $cashTransaction): HttpResponse
    {
        $user = $request->user();
        if ($cashTransaction->business_id !== $user?->business_id) {
            abort(403, AuthorizationMessage::CANT_ACCESS_DATA);
        }

        return $this->pdfService->generateVoucherPdf($cashTransaction);
    }

    public function export(GetCashTransactionRequest $request): JsonResponse|RedirectResponse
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
            'start_date' => $dateRange['start_date'],
            'end_date' => $dateRange['end_date'],
        ];

        $accessibleOutlets = SelectedOutlet::make($user)->getAccessibleOutletsList();
        $accessibleOutletIds = array_values(array_filter(array_map(
            fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item->id,
            $accessibleOutlets
        )));
        $targetOutletIds = $effectiveOutletId !== null ? [$effectiveOutletId] : $accessibleOutletIds;

        ExportCashTransactionsJob::dispatch($user, $user->business_id, $targetOutletIds, $filters);

        $message = 'Ekspor data Kas & Arus Kas sedang diproses. Anda akan menerima notifikasi saat berkas siap diunduh.';
        if ($request->wantsJson()) {
            return Response::json(['message' => $message]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }
}
