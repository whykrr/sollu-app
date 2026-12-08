<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Transactions;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Transactions\CashFlows\StoreCashCategoryRequest;
use App\Http\Requests\App\Transactions\CashFlows\UpdateCashCategoryRequest;
use App\Models\Transactions\CashCategory;
use App\Services\App\CashFlow\CashCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;

class CashCategoryController extends Controller
{
    public function __construct(
        private readonly CashCategoryService $categoryService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $categories = $this->categoryService->listForBusiness($user->business_id, $user->id);

        return Response::json([
            'data' => $categories,
        ]);
    }

    public function store(StoreCashCategoryRequest $request): JsonResponse|RedirectResponse
    {
        $category = $this->categoryService->create($request->validated(), $request->user());

        if ($request->wantsJson()) {
            return Response::json([
                'message' => ResourceMessage::CREATE_SUCCESS,
                'data' => $category,
            ], 201);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, ResourceMessage::CREATE_SUCCESS);
    }

    public function update(UpdateCashCategoryRequest $request, CashCategory $cashCategory): JsonResponse|RedirectResponse
    {
        $updated = $this->categoryService->update($cashCategory, $request->validated(), $request->user());

        if ($request->wantsJson()) {
            return Response::json([
                'message' => ResourceMessage::UPDATE_SUCCESS,
                'data' => $updated,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, ResourceMessage::UPDATE_SUCCESS);
    }

    public function destroy(Request $request, CashCategory $cashCategory): JsonResponse|RedirectResponse
    {
        $this->categoryService->delete($cashCategory, $request->user());

        if ($request->wantsJson()) {
            return Response::json([
                'message' => ResourceMessage::DELETE_SUCCESS,
            ]);
        }

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, ResourceMessage::DELETE_SUCCESS);
    }
}
