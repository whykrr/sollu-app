<?php

namespace App\Http\Controllers\App\Inventory;

use App\Enums\PermissionEnum;
use App\Enums\StockOpnameStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\StockOpname\StoreStockOpnameRequest;
use App\Http\Requests\App\Inventory\StockOpname\UpdateStockOpnameRequest;
use App\Models\Inventory\StockOpname;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockOpnameService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockOpnameController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, InventorySodService $sodService)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = $request->user();
        $sort = $request->query('sort', 'created_at');
        $direction = $request->query('direction', 'desc');

        $filterKeys = ['search', 'status', 'outlet_id', 'date_from', 'date_to'];
        $filters = $request->only($filterKeys);
        $filters['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filters['outlet_id'] ?? null);

        $opnames = StockOpname::query()
            ->currentBusiness()
            ->with(['outlet', 'rejector:id,name'])
            ->withCount('items')
            ->filters($filters)
            ->sortable($sort, $direction)
            ->paginate($request->query('per_page', 20))
            ->withQueryString();

        $opnames->getCollection()->each(function (StockOpname $opname) use ($user, $sodService) {
            $this->appendActionCapabilities($opname, $user, $sodService);
        });

        // Determine if we show Create Opname Form immediately
        $showForm = $request->query('action') === 'create';

        return inertia('Inventory/StockOpname/Index', [
            'opnames' => $opnames,
            'filters' => [
                ...$filters,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'showForm' => $showForm,
        ]);
    }

    /**
     * Fetch a specific stock opname detail via Axios.
     */
    public function show($id, InventorySodService $sodService)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = Auth::user();
        $opname = StockOpname::query()
            ->currentBusiness()
            ->with(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom:id,name,code'])
            ->findOrFail($id);

        $this->appendActionCapabilities($opname, $user, $sodService);
        $payload = $opname->toArray();

        // Enforce Blind Count server-side while counting is still in progress
        if ($opname->is_blind_count && $opname->status === StockOpnameStatus::InProgress) {
            $payload['items'] = collect($payload['items'] ?? [])->map(function (array $item): array {
                $item['system_qty'] = null;
                $item['system_qty_formatted'] = null;
                $item['difference_qty'] = null;
                $item['difference_qty_formatted'] = null;

                return $item;
            })->all();
        }

        return response()->json($payload);
    }

    public function store(StoreStockOpnameRequest $request, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_CREATE->value);
        $service->createOpname($request->validated(), Auth::user());

        return redirect()->back()->with('success', 'Sesi stock opname berhasil dimulai. Silakan catat hasil penghitungan fisik.');
    }

    public function update(UpdateStockOpnameRequest $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_UPDATE->value);
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $validated = $request->validated();
        $isFinal = (bool) ($validated['is_final'] ?? false);

        $updated = $service->updateOpname($opname, $validated, Auth::user(), $isFinal);

        $message = match ($updated->status) {
            StockOpnameStatus::Approved => 'Stock opname berhasil diselesaikan dan saldo persediaan telah disesuaikan.',
            StockOpnameStatus::PendingApproval => 'Hasil penghitungan fisik berhasil disimpan dan diajukan untuk persetujuan.',
            default => 'Progres penghitungan fisik stock opname berhasil disimpan.',
        };

        return redirect()->back()->with('success', $message);
    }

    public function reopen(string $id, StockOpnameService $service, InventorySodService $sodService)
    {
        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);

        $sodService->assertCanEditRejectedDocument(
            $user,
            $opname->created_by,
            PermissionEnum::INVENTORY_OPNAME_CREATE,
            PermissionEnum::INVENTORY_OPNAME_UPDATE,
            $user->business,
        );

        try {
            $service->reopenRejectedOpname($opname, $user);

            return redirect()->back()->with('success', 'Dokumen stock opname dibuka kembali untuk revisi dan penghitungan ulang.');
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function destroy(string $id, StockOpnameService $service, InventorySodService $sodService)
    {
        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);

        $isRejected = $opname->status === StockOpnameStatus::Rejected;
        if ($isRejected) {
            $sodService->assertCanDeleteRejectedDocument(
                $user,
                $opname->created_by,
                PermissionEnum::INVENTORY_OPNAME_CREATE,
                PermissionEnum::INVENTORY_OPNAME_DELETE,
                $user->business,
            );
        } else {
            $this->authorize(PermissionEnum::INVENTORY_OPNAME_DELETE->value);
        }

        try {
            $service->deleteOpname($opname, $user);

            $message = $isRejected
                ? 'Dokumen stock opname yang ditolak berhasil dihapus.'
                : 'Sesi stock opname berhasil dibatalkan.';

            return redirect()->back()->with('success', $message);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    private function appendActionCapabilities(StockOpname $opname, $user, InventorySodService $sodService): void
    {
        $canEdit = match ($opname->status) {
            StockOpnameStatus::InProgress => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPNAME_UPDATE->value)),
            StockOpnameStatus::Rejected => $sodService->canEditRejectedDocument(
                $user,
                $opname->created_by,
                PermissionEnum::INVENTORY_OPNAME_CREATE,
                PermissionEnum::INVENTORY_OPNAME_UPDATE,
                $user->business,
            ),
            default => false,
        };

        $canDelete = match ($opname->status) {
            StockOpnameStatus::InProgress => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPNAME_DELETE->value)),
            StockOpnameStatus::Rejected => $sodService->canDeleteRejectedDocument(
                $user,
                $opname->created_by,
                PermissionEnum::INVENTORY_OPNAME_CREATE,
                PermissionEnum::INVENTORY_OPNAME_DELETE,
                $user->business,
            ),
            default => false,
        };

        $canApprove = $opname->status === StockOpnameStatus::PendingApproval
            && $sodService->canApproveDocument(
                $user->business,
                'stock_opname',
                $opname->created_by,
                $user,
                PermissionEnum::INVENTORY_OPNAME_VALIDATE,
            );

        $opname->setAttribute('can_edit', $canEdit);
        $opname->setAttribute('can_delete', $canDelete);
        $opname->setAttribute('can_approve', $canApprove);
        $opname->setAttribute('can_reject', $canApprove);
    }

    public function approve(UpdateStockOpnameRequest $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VALIDATE->value);
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);

        try {
            $service->completeOpname($opname, $request->validated(), Auth::user());

            return redirect()->back()->with('success', 'Stock opname berhasil disetujui dan saldo persediaan telah disesuaikan.');
        } catch (\Exception $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function reject(Request $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VALIDATE->value);
        $request->validate(['notes' => 'required|string']);

        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);

        try {
            $service->rejectOpname($opname, $request->only('notes'), Auth::user());

            return redirect()->back()->with('success', 'Dokumen stock opname telah ditolak.');
        } catch (\Exception $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function void(Request $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_DELETE->value);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);

        try {
            $service->voidOpname($opname, Auth::user(), $validated['reason'] ?? null);

            return redirect()->back()->with('success', 'Dokumen stock opname berhasil dibatalkan (void) dan saldo dikembalikan.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function exportPdf(string $id)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $opname = StockOpname::query()
            ->with([
                'outlet',
                'creator',
                'approver',
                'items.inventoryItem.uom',
            ])
            ->currentBusiness()
            ->findOrFail($id);

        $business = Auth::user()->business;

        $pdf = Pdf::loadView('pdf.inventory.stock-opname', [
            'data' => $opname,
            'business' => $business,
            'outlet' => $opname->outlet,
        ])->setPaper('a4', 'landscape');

        return $pdf->download('Stock_Opname_'.$opname->opname_number.'.pdf');
    }
}
