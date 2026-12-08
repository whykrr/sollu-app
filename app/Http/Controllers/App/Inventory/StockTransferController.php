<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Enums\StockTransferStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Transfer\GetStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\ProcessStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\StoreStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\UpdateStockTransferRequest;
use App\Http\Requests\App\Inventory\Transfer\VoidStockTransferRequest;
use App\Models\Inventory\StockTransfer;
use App\Models\Outlet;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockTransferService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class StockTransferController extends Controller
{
    public function __construct(
        protected StockTransferService $stockTransferService
    ) {}

    public function index(GetStockTransferRequest $request)
    {
        $business = Auth::user()->business;
        $activeOutletsCount = $business?->outlets()->where('is_active', true)->count() ?? 0;
        if ($activeOutletsCount <= 1) {
            return redirect()->route('inventories.items.index')->with(
                FlashDataVariable::FAILED->value,
                'Fitur Mutasi Stok membutuhkan minimal 2 outlet aktif.'
            );
        }

        $businessId = Auth::user()->business_id;

        $sort = $request->input('sort', 'created_at');
        $direction = $request->input('direction', 'desc');

        $dateRange = DatePresetEnum::resolveRange(
            $request->input('preset'),
            $request->input('date_from'),
            $request->input('date_to')
        );

        $filterData = array_merge(
            $request->only(['search', 'status', 'transfer_mode', 'from_outlet_id', 'to_outlet_id', 'outlet_id', 'transfer_type']),
            [
                'preset' => $dateRange['preset'],
                'date_from' => $dateRange['start_date'],
                'date_to' => $dateRange['end_date'],
            ]
        );
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($request->user(), $filterData['outlet_id'] ?? null);

        $transfers = StockTransfer::query()
            ->where('business_id', $businessId)
            ->with(['fromOutlet:id,name', 'toOutlet:id,name', 'requester:id,name'])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($request->input('per_page', 20))
            ->withQueryString();

        $params = array_merge($filterData, [
            'sort' => $sort,
            'direction' => $direction,
        ]);

        $businessOutlets = Outlet::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'is_stock_frozen'])
            ->values()
            ->all();

        return inertia('Inventory/Transfer/Index', [
            'transfers' => $transfers,
            'filters' => $params,
            'params' => $params,
            'businessOutlets' => $businessOutlets,
        ]);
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
            $transfer = $this->stockTransferService->createTransfer($request->validated(), $request->user());

            $message = match ($transfer->status) {
                StockTransferStatus::Completed => 'Mutasi stok 1-langkah berhasil diselesaikan seketika.',
                StockTransferStatus::InTransit => 'Mutasi stok berhasil dibuat dan barang langsung ditandai dalam perjalanan.',
                default => 'Permintaan mutasi stok berhasil disimpan sebagai draf. Menunggu persetujuan.',
            };

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                $message
            );
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function show(StockTransfer $transfer)
    {
        Gate::authorize(PermissionEnum::INVENTORY_TRANSFER_VIEW->value);
        $user = Auth::user();
        abort_if($transfer->business_id !== $user->business_id, 404);
        abort_if(! $this->stockTransferService->canUserView($transfer, $user), 403, 'Anda tidak memiliki akses untuk melihat dokumen transfer stok ini.');

        $transfer->load([
            'fromOutlet:id,name,is_stock_frozen',
            'toOutlet:id,name,is_stock_frozen',
            'requester:id,name',
            'approver:id,name',
            'receiver:id,name',
            'shipper:id,name',
            'voidedBy:id,name',
            'items.inventoryItem.uom:id,name,code',
        ]);

        return response()->json([
            'data' => $transfer,
        ]);
    }

    public function exportPdf(StockTransfer $transfer)
    {
        Gate::authorize(PermissionEnum::INVENTORY_TRANSFER_VIEW->value);
        $user = Auth::user();
        abort_if($transfer->business_id !== $user->business_id, 404);
        abort_if(! $this->stockTransferService->canUserView($transfer, $user), 403, 'Anda tidak memiliki akses untuk mengunduh dokumen transfer stok ini.');

        $transfer->load([
            'fromOutlet',
            'toOutlet',
            'requester',
            'approver',
            'receiver',
            'shipper',
            'voidedBy',
            'items.inventoryItem.uom',
        ]);

        $pdf = Pdf::loadView('pdf.inventory.transfer-detail', [
            'data' => $transfer,
            'business' => Auth::user()->business,
            'outlet' => $transfer->fromOutlet,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Transfer_Stok_'.$transfer->transfer_number.'.pdf');
    }

    public function update(UpdateStockTransferRequest $request, StockTransfer $transfer)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);

        try {
            $this->stockTransferService->updateTransfer($transfer, $request->validated(), $request->user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Mutasi stok berhasil diperbarui.'
            );
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function approve(StockTransfer $transfer, InventorySodService $sodService)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);
        $business = Auth::user()?->business;

        if ($sodService->isSupervisionEnabled($business)) {
            abort_if(! Auth::user()?->can(PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value), 403, 'Kamu tidak memiliki wewenang supervisi untuk memvalidasi transfer stok ini.');
        } else {
            abort_if(
                ! Auth::user()?->can(PermissionEnum::INVENTORY_TRANSFER_UPDATE->value) &&
                ! Auth::user()?->can(PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value),
                403
            );
        }

        try {
            $this->stockTransferService->approveTransfer($transfer, Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Mutasi stok berhasil disetujui.'
            );
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function reject(Request $request, StockTransfer $transfer)
    {
        abort_if($transfer->business_id !== Auth::user()->business_id, 404);
        $this->authorize(PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value);

        $request->validate(['notes' => 'required|string']);

        try {
            $this->stockTransferService->rejectTransfer($transfer, $request->only('notes'), Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Mutasi stok berhasil ditolak.'
            );
        } catch (AuthorizationException $e) {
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
        } catch (AuthorizationException $e) {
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
        } catch (AuthorizationException $e) {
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
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }
}
