<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\DatePresetEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\StockInitiationType;
use App\Enums\StockTransferStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Transfer\ApproveStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\GetStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\ProcessStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\StoreStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\UpdateStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\VoidStockTransferRequest;
use App\Http\Resources\Inventory\StockTransferResource;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\StockTransfer;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Inventory\InterOutletWorkflowPolicy;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockTransferService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockTransferController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        protected StockTransferService $stockTransferService
    ) {}

    public function index(GetStockTransferRequest $request, InventorySodService $sodService)
    {
        $user = Auth::user();
        $businessId = $user->business_id;
        $business = $this->resolveBusiness($user);

        $businessOutlets = Outlet::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'is_stock_frozen'])
            ->values();

        if ($businessOutlets->count() <= 1) {
            return redirect()->route('inventories.items.index')->with(
                FlashDataVariable::FAILED->value,
                'Fitur Mutasi Stok membutuhkan minimal 2 outlet aktif.'
            );
        }

        $sort = $request->input('sort', 'created_at');
        $direction = $request->input('direction', 'desc');

        $dateRange = DatePresetEnum::resolveRange(
            $request->input('preset'),
            $request->input('date_from'),
            $request->input('date_to')
        );

        $filterData = array_merge(
            $request->only(['search', 'status', 'transfer_mode', 'initiation_type', 'from_outlet_id', 'to_outlet_id', 'outlet_id', 'transfer_type']),
            [
                'preset' => $dateRange['preset'],
                'date_from' => $dateRange['start_date'],
                'date_to' => $dateRange['end_date'],
            ]
        );
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filterData['outlet_id'] ?? null);

        $transfers = StockTransfer::query()
            ->where('stock_transfers.business_id', $businessId)
            ->where('stock_transfers.status', '!=', StockTransferStatus::Draft->value)
            ->leftJoin('outlets as from_outlets', 'stock_transfers.from_outlet_id', '=', 'from_outlets.id')
            ->leftJoin('outlets as to_outlets', 'stock_transfers.to_outlet_id', '=', 'to_outlets.id')
            ->leftJoin('users as requesters', 'stock_transfers.requested_by', '=', 'requesters.id')
            ->select([
                'stock_transfers.id',
                'stock_transfers.business_id',
                'stock_transfers.from_outlet_id',
                'stock_transfers.to_outlet_id',
                'stock_transfers.transfer_number',
                'stock_transfers.status',
                'stock_transfers.transfer_mode',
                'stock_transfers.initiation_type',
                'stock_transfers.requires_approval',
                'stock_transfers.notes',
                'stock_transfers.requested_by',
                'stock_transfers.rejected_by',
                'stock_transfers.rejected_at',
                'stock_transfers.rejection_reason',
                'stock_transfers.created_at',
                'from_outlets.name as _from_outlet_name',
                'to_outlets.name as _to_outlet_name',
                'requesters.name as _requester_name',
            ])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($request->input('per_page', 20))
            ->withQueryString();

        $transfers->getCollection()->each(function (StockTransfer $row) use ($user) {
            $row->setRelation(
                'fromOutlet',
                $row->from_outlet_id ? (new Outlet)->forceFill(['id' => $row->from_outlet_id, 'name' => $row->_from_outlet_name]) : null
            );
            $row->setRelation(
                'toOutlet',
                $row->to_outlet_id ? (new Outlet)->forceFill(['id' => $row->to_outlet_id, 'name' => $row->_to_outlet_name]) : null
            );
            $row->setRelation(
                'requester',
                $row->requested_by ? (new User)->forceFill(['id' => $row->requested_by, 'name' => $row->_requester_name])->makeHidden(['has_pin', 'has_web_access', 'photo_url']) : null
            );
            $caps = $this->stockTransferService->resolveActionCapabilities($row, $user);
            $row->setAttribute('can_edit', $caps['can_edit']);
            $row->setAttribute('can_delete', $caps['can_delete']);
            $row->setAttribute('can_approve', $caps['can_approve']);
            $row->setAttribute('can_reject', $caps['can_reject']);
            $row->setAttribute('can_receive', $caps['can_receive']);
            $row->makeHidden(['_from_outlet_name', '_to_outlet_name', '_requester_name']);
        });

        $params = array_merge($filterData, [
            'sort' => $sort,
            'direction' => $direction,
        ]);

        $isSupervisionEnabled = ! $sodService->canBypass($business, $user)
            && $sodService->isSupervisionEnabledFor($business, 'stock_transfer_approval');

        $transferSettings = $business?->getInventoryTransferSettings() ?? [
            'transfer_mode' => 'direct',
            'show_hpp' => true,
            'allow_stock_request' => false,
            'allow_partial_fulfillment' => false,
        ];

        $incomingRequestsCount = StockTransfer::query()
            ->where('business_id', $businessId)
            ->where('initiation_type', StockInitiationType::PULL->value)
            ->where('status', StockTransferStatus::Requested->value)
            ->when($filterData['outlet_id'] ?? null, fn ($q, $oid) => $q->where('from_outlet_id', $oid))
            ->count();

        $accessibleOutletIds = $this->stockTransferService->getAccessibleOutletIds($user, $business);

        return inertia('Inventory/Transfer/Index', [
            'transfers' => $transfers,
            'filters' => $params,
            'params' => $params,
            'businessOutlets' => $businessOutlets->all(),
            'accessibleOutletIds' => $accessibleOutletIds,
            'transferSettings' => $transferSettings,
            'incomingRequestsCount' => $incomingRequestsCount,
            'canViewHpp' => $business ? $business->canUserViewTransferHpp($user) : false,
            'isSupervisionEnabled' => $isSupervisionEnabled,
            'allowNegativeStock' => $business?->isNegativeStockAllowed() ?? false,
        ]);
    }

    /**
     * Single-query O(1) item search for Stock Transfer form picker.
     */
    public function searchItems(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_TRANSFER_VIEW->value);

        $user = Auth::user();
        $businessId = $user->business_id;
        $business = $this->resolveBusiness($user);
        $canViewHpp = $business?->canUserViewTransferHpp($user) ?? false;
        $outletId = trim((string) $request->input('outlet_id', ''));
        $search = trim((string) ($request->input('query') ?? $request->input('search', '')));
        $limit = max(1, min(100, (int) $request->input('limit', 20)));

        if ($outletId !== '') {
            $outletExists = SelectedOutlet::make($user)->outletExistsInBusiness($outletId, activeOnly: true);

            abort_if(! $outletExists, 403, 'Outlet tidak ditemukan atau tidak aktif.');

            $initiationType = strtolower(trim((string) $request->input('initiation_type', 'push')));
            $allowCrossOutletRequest = $initiationType === StockInitiationType::PULL->value
                && ($business?->isTransferStockRequestEnabled() ?? false);

            abort_if(
                ! $allowCrossOutletRequest && ! $this->stockTransferService->userHasOutletAccess($user, $business, $outletId),
                403,
                'Anda tidak memiliki akses ke outlet asal yang dipilih.'
            );
        }

        $query = DB::table('inventory_items')
            ->where('inventory_items.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->leftJoin('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('uoms as ii_uoms', 'inventory_items.uom_id', '=', 'ii_uoms.id')
            ->leftJoin('uoms as pi_uoms', 'product_items.uom_id', '=', 'pi_uoms.id')
            ->where(function ($q) {
                $q->whereNull('inventory_items.product_item_id')
                    ->orWhere(function ($pq) {
                        $pq->where('product_items.track_inventory', true)
                            ->whereNull('product_items.deleted_at');
                    });
            });

        if ($outletId !== '') {
            $query->leftJoin('inventory_balances', function ($join) use ($businessId, $outletId) {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.business_id', '=', $businessId)
                    ->where('inventory_balances.outlet_id', '=', $outletId);
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereLike('inventory_items.name', "%{$search}%")
                    ->orWhereLike('product_items.name', "%{$search}%")
                    ->orWhereLike('product_items.sku', "%{$search}%")
                    ->orWhereLike('products.code', "%{$search}%")
                    ->orWhereLike('products.name', "%{$search}%")
                    ->orWhereLike('product_items.barcode', "%{$search}%");
            });
        }

        $selectColumns = [
            'inventory_items.id',
            DB::raw('COALESCE(inventory_items.name, product_items.name) as name'),
            DB::raw('COALESCE(product_items.sku, products.code) as sku'),
            'product_items.barcode',
            DB::raw("COALESCE(ii_uoms.name, pi_uoms.name, 'Pcs') as uom_name"),
            DB::raw("COALESCE(ii_uoms.code, pi_uoms.code, 'Pcs') as uom_code"),
        ];

        if ($outletId !== '') {
            $selectColumns[] = DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock');
            $selectColumns[] = DB::raw('COALESCE(inventory_balances.reserved_stock, 0) as reserved_stock');
            if ($canViewHpp) {
                $selectColumns[] = 'inventory_balances.average_cost';
                $selectColumns[] = 'inventory_balances.last_cost';
            }
        }

        $items = $query
            ->select($selectColumns)
            ->orderBy('name')
            ->limit($limit)
            ->get();

        $items->transform(function ($item) use ($outletId, $canViewHpp) {
            $item->current_stock = $outletId !== '' ? (float) ($item->current_stock ?? 0) : 0.0;
            $item->reserved_stock = $outletId !== '' ? max(0.0, (float) ($item->reserved_stock ?? 0)) : 0.0;
            $item->available_stock = $item->current_stock - $item->reserved_stock;
            if ($canViewHpp && $outletId !== '') {
                $avg = (float) ($item->average_cost ?? 0);
                $item->average_cost = $avg > 0 ? $avg : (float) ($item->last_cost ?? 0);
            } else {
                $item->average_cost = null;
            }
            unset($item->last_cost);

            return $item;
        });

        return response()->json(['data' => $items]);
    }

    public function create()
    {
        $business = Auth::user()->business;
        $activeOutletsCount = $business?->outlets()->where('is_active', true)->count() ?? 0;
        if ($activeOutletsCount <= 1) {
            return redirect()->route('inventories.items.index')->with(
                FlashDataVariable::FAILED->value,
                'Fitur Mutasi Stok membutuhkan minimal 2 outlet aktif.'
            );
        }

        return redirect()->route('inventory.transfers.index');
    }

    public function store(StoreStockTransferRequest $request)
    {
        try {
            $data = array_merge($request->validated(), [
                'submit_action' => 'submit',
                'is_draft' => false,
            ]);
            $transfer = $this->stockTransferService->createTransfer($data, $request->user());
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::StockTransfer);

            $message = match ($transfer->status) {
                StockTransferStatus::Draft => 'Draf mutasi stok berhasil disimpan.',
                StockTransferStatus::Requested => 'Permintaan mutasi stok berhasil dikirim ke outlet penyedia.',
                StockTransferStatus::Completed => 'Mutasi stok 1-langkah berhasil diselesaikan seketika.',
                StockTransferStatus::InTransit => 'Mutasi stok berhasil dibuat dan barang langsung ditandai dalam perjalanan.',
                default => 'Pengajuan mutasi stok berhasil dikirim. Menunggu persetujuan supervisor.',
            };

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                $message
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function show(StockTransfer $transfer): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_TRANSFER_VIEW->value);
        $user = Auth::user();
        abort_if($transfer->business_id !== $user->business_id, 404);
        abort_if(! $this->stockTransferService->canUserView($transfer, $user), 403, 'Anda tidak memiliki akses untuk melihat dokumen mutasi stok ini.');

        $business = $this->resolveBusiness($user);
        $canViewHpp = $business?->canUserViewTransferHpp($user) ?? false;

        $this->loadTransferGraph($transfer);
        $this->hydrateTransferItemBalances($transfer);
        $capabilities = $this->stockTransferService->resolveActionCapabilities($transfer, $user);

        return response()->json([
            'data' => (new StockTransferResource($transfer, $canViewHpp, $capabilities))->resolve(),
        ]);
    }

    public function exportPdf(StockTransfer $transfer)
    {
        Gate::authorize(PermissionEnum::INVENTORY_TRANSFER_VIEW->value);
        $user = Auth::user();
        abort_if($transfer->business_id !== $user->business_id, 404);
        abort_if(! $this->stockTransferService->canUserView($transfer, $user), 403, 'Anda tidak memiliki akses untuk mengunduh dokumen mutasi stok ini.');

        $business = $this->resolveBusiness($user);
        $canViewHpp = $business?->canUserViewTransferHpp($user) ?? false;

        $this->loadTransferGraph($transfer);

        $isReceived = in_array($transfer->status, [StockTransferStatus::Completed], true)
            || ($transfer->status === StockTransferStatus::Void && $transfer->received_at !== null);
        $hasQtyAdjustment = $transfer->initiation_type === StockInitiationType::PULL
            && $transfer->items->contains(fn ($i) => $i->qty_requested !== null && abs((float) $i->qty_requested - (float) $i->qty) > 0.0001);
        $orientation = ($canViewHpp && ($isReceived || $hasQtyAdjustment)) ? 'landscape' : 'portrait';

        $pdf = Pdf::loadView('pdf.inventory.transfer-detail', [
            'data' => $transfer,
            'business' => $business,
            'outlet' => $transfer->fromOutlet,
            'canViewHpp' => $canViewHpp,
        ])->setPaper('a4', $orientation);

        return $pdf->download('Transfer_Stok_'.$transfer->transfer_number.'.pdf');
    }

    public function update(UpdateStockTransferRequest $request, StockTransfer $transfer)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);
        $wasRejected = $transfer->status === StockTransferStatus::Rejected;

        try {
            $updated = $this->stockTransferService->updateTransfer($transfer, $request->validated(), $request->user());

            $message = match (true) {
                $wasRejected && $updated->status === StockTransferStatus::Requested => 'Permintaan mutasi stok berhasil direvisi dan diajukan ulang ke outlet penyedia.',
                $wasRejected && $updated->status === StockTransferStatus::Completed => 'Mutasi stok berhasil direvisi dan diselesaikan.',
                $wasRejected && $updated->status === StockTransferStatus::InTransit => 'Mutasi stok berhasil direvisi dan barang dalam perjalanan.',
                $wasRejected && $updated->status === StockTransferStatus::Pending => 'Mutasi stok berhasil direvisi dan diajukan ulang.',
                $updated->status === StockTransferStatus::Requested => 'Permintaan mutasi stok berhasil diperbarui dan dikirim.',
                $updated->status === StockTransferStatus::Completed => 'Mutasi stok berhasil diperbarui dan diselesaikan.',
                $updated->status === StockTransferStatus::InTransit => 'Mutasi stok berhasil diperbarui dan barang dalam perjalanan.',
                $updated->status === StockTransferStatus::Pending => 'Pengajuan mutasi stok berhasil diperbarui.',
                default => 'Draf mutasi stok berhasil diperbarui.',
            };

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                $message
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function destroy(StockTransfer $transfer, InventorySodService $sodService)
    {
        $user = Auth::user();
        abort_if($transfer->business_id !== $user->business_id, 404);

        $isRejected = $transfer->status === StockTransferStatus::Rejected;
        if ($isRejected) {
            $sodService->assertCanDeleteRejectedDocument(
                $user,
                $transfer->requested_by,
                PermissionEnum::INVENTORY_TRANSFER_CREATE,
                PermissionEnum::INVENTORY_TRANSFER_DELETE,
                $this->resolveBusiness($user),
            );
        } else {
            Gate::authorize(PermissionEnum::INVENTORY_TRANSFER_DELETE->value);
        }

        try {
            $this->stockTransferService->deleteDraft($transfer, $user);

            $message = $isRejected
                ? 'Dokumen mutasi stok yang ditolak berhasil dihapus.'
                : 'Draf mutasi stok berhasil dihapus.';

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                $message
            );
        } catch (AuthorizationException|ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function approve(ApproveStockTransferRequest $request, StockTransfer $transfer)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);

        try {
            $approved = $this->stockTransferService->approveTransfer(
                $transfer,
                $request->user(),
                $request->validated()
            );

            $message = $approved->status === StockTransferStatus::InTransit
                ? 'Mutasi stok disetujui dan barang langsung dikirim (Dalam Perjalanan).'
                : 'Mutasi stok disetujui dan langsung selesai.';

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                $message
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function reject(Request $request, StockTransfer $transfer, InventorySodService $sodService, InterOutletWorkflowPolicy $workflowPolicy)
    {
        $user = Auth::user();
        abort_if($transfer->business_id !== $user->business_id, 404);
        $business = $this->resolveBusiness($user);

        $sodEnabled = $sodService->isSupervisionEnabledFor($business, 'stock_transfer_approval');
        abort_if(
            ! $workflowPolicy->hasValidationPermission(
                $user,
                $sodEnabled,
                PermissionEnum::INVENTORY_TRANSFER_VALIDATE,
                PermissionEnum::INVENTORY_TRANSFER_UPDATE,
            ),
            403,
            'Kamu tidak memiliki wewenang untuk menolak mutasi stok ini.'
        );

        $request->validate(['notes' => 'required|string|max:500']);

        try {
            $this->stockTransferService->rejectTransfer($transfer, $request->only('notes'), $user);

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Mutasi stok berhasil ditolak.'
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function ship(StockTransfer $transfer)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);
        $this->authorize(PermissionEnum::INVENTORY_TRANSFER_UPDATE->value);

        try {
            $this->stockTransferService->shipTransfer($transfer, Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Barang mutasi berhasil ditandai dalam perjalanan.'
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function receive(ProcessStockTransferRequest $request, StockTransfer $transfer)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);

        try {
            $this->stockTransferService->completeTransfer($transfer, $request->validated(), Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Barang mutasi telah diterima dan stok telah disesuaikan.'
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function void(VoidStockTransferRequest $request, StockTransfer $transfer)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);

        try {
            $this->stockTransferService->voidTransfer($transfer, $request->validated(), Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Mutasi stok berhasil dibatalkan (void).'
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    protected function resolveBusiness(User $user): ?Business
    {
        return $user->relationLoaded('business') && $user->business
            ? $user->business
            : ($user->business_id ? Business::findCached($user->business_id) : null);
    }

    /**
     * Load outlets, users, items, and inventory items via deduplicated batch queries.
     */
    protected function loadTransferGraph(StockTransfer $transfer): void
    {
        $outletIds = array_values(array_unique(array_filter([$transfer->from_outlet_id, $transfer->to_outlet_id])));
        $outlets = Outlet::query()
            ->whereIn('id', $outletIds)
            ->get(['id', 'name', 'address', 'phone', 'is_stock_frozen'])
            ->keyBy('id');

        $transfer->setRelation('fromOutlet', $outlets->get($transfer->from_outlet_id));
        $transfer->setRelation('toOutlet', $outlets->get($transfer->to_outlet_id));

        $userIds = array_values(array_unique(array_filter([
            $transfer->requested_by,
            $transfer->approved_by,
            $transfer->shipped_by,
            $transfer->received_by,
            $transfer->rejected_by,
            $transfer->voided_by,
        ])));

        $users = $userIds !== []
            ? User::query()
                ->whereIn('id', $userIds)
                ->get(['id', 'name'])
                ->each(fn (User $u) => $u->makeHidden(['has_pin', 'has_web_access', 'photo_url']))
                ->keyBy('id')
            : collect();

        $transfer->setRelation('requester', $transfer->requested_by ? $users->get($transfer->requested_by) : null);
        $transfer->setRelation('approver', $transfer->approved_by ? $users->get($transfer->approved_by) : null);
        $transfer->setRelation('shipper', $transfer->shipped_by ? $users->get($transfer->shipped_by) : null);
        $transfer->setRelation('receiver', $transfer->received_by ? $users->get($transfer->received_by) : null);
        $transfer->setRelation('rejecter', $transfer->rejected_by ? $users->get($transfer->rejected_by) : null);
        $transfer->setRelation('voidedBy', $transfer->voided_by ? $users->get($transfer->voided_by) : null);

        $transfer->load([
            'items.inventoryItem:id,business_id,product_item_id,uom_id,name',
            'items.inventoryItem.uom:id,name,code',
            'items.inventoryItem.productItem:id,product_id,sku,barcode',
            'items.inventoryItem.productItem.product:id,code',
        ]);
    }

    /**
     * Hydrate live source-outlet stock, reserved_stock, and available_stock in a single batched query.
     */
    protected function hydrateTransferItemBalances(StockTransfer $transfer): void
    {
        if (! $transfer->relationLoaded('items') || $transfer->items->isEmpty()) {
            return;
        }

        $itemIds = $transfer->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
        if ($itemIds === []) {
            return;
        }

        $balances = InventoryBalance::query()
            ->where('business_id', $transfer->business_id)
            ->where('outlet_id', $transfer->from_outlet_id)
            ->whereIn('inventory_item_id', $itemIds)
            ->get(['inventory_item_id', 'current_stock', 'reserved_stock'])
            ->keyBy('inventory_item_id');

        $transfer->items->each(function ($item) use ($balances): void {
            $bal = $balances->get($item->inventory_item_id);
            $cur = (float) ($bal?->current_stock ?? 0.0);
            $res = max(0.0, (float) ($bal?->reserved_stock ?? 0.0));
            $item->setAttribute('current_stock', $cur);
            $item->setAttribute('reserved_stock', $res);
            $item->setAttribute('available_stock', $cur - $res);
        });
    }
}
