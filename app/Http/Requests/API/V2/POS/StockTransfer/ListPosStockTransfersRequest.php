<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockTransfer;

use App\Enums\StockInitiationType;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListPosStockTransfersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(array_column(StockTransferStatus::cases(), 'value'))],
            'exclude_drafts' => ['nullable', 'boolean'],
            'transfer_mode' => ['nullable', 'string', Rule::in(array_column(StockTransferMode::cases(), 'value'))],
            'transfer_type' => ['nullable', 'string', Rule::in(['all', 'outgoing', 'incoming', 'incoming_requests'])],
            'initiation_type' => ['nullable', 'string', Rule::in(array_column(StockInitiationType::cases(), 'value'))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort' => ['nullable', 'string', Rule::in(['transfer_number', 'created_at', 'status', 'transfer_mode'])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
