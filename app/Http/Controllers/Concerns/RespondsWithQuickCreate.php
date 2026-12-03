<?php

namespace App\Http\Controllers\Concerns;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

trait RespondsWithQuickCreate
{
    /**
     * Return a 201 JSON response for AJAX quick-create requests, or redirect back for Inertia requests.
     */
    protected function quickCreateSuccessResponse(
        Request $request,
        mixed $resource,
        string $message = ResourceMessage::CREATE_SUCCESS
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'data' => $resource,
                'message' => $message,
            ], 201);
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            $message
        );
    }

    /**
     * Return a 422 JSON error response for AJAX quick-create requests, or redirect back with flash error.
     */
    protected function quickCreateErrorResponse(
        Request $request,
        string $message
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
            ], 422);
        }

        return redirect()->back()->with(
            FlashDataVariable::FAILED->value,
            'Terjadi kesalahan: '.$message
        );
    }
}
