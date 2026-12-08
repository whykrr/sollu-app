<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Services\App\SalesInvoice\SalesInvoiceSettingResolver;
use Illuminate\Http\Request;

class OutletController extends Controller
{
    public function __construct(
        private readonly SalesInvoiceSettingResolver $salesInvoiceSettingResolver
    ) {}

    /**
     * Retrieve all active outlets for the current business.
     * Note: Intentionally no authorization check to allow internal UI components (like filters) to fetch outlets freely.
     */
    public function index(Request $request)
    {
        $outlets = Outlet::currentBusiness()
            ->active()
            ->select('id', 'name', 'is_stock_frozen')
            ->orderBy('name')
            ->get();

        return response()->json($outlets);
    }

    public function salesSettings(Request $request)
    {
        $outletId = $request->input('outlet_id');
        $outlet = $outletId
            ? Outlet::currentBusiness()
                ->select(['id', 'business_id', 'name'])
                ->where('id', $outletId)
                ->first()
            : null;

        return response()->json([
            'data' => $this->salesInvoiceSettingResolver->resolve($outlet),
        ]);
    }
}
