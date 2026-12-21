<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Enums\StockInitiationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListPosStockConversionsRequest extends FormRequest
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
            'status' => ['nullable', 'string', Rule::in(array_column(StockConversionStatus::cases(), 'value'))],
            'exclude_drafts' => ['nullable', 'boolean'],
            'conversion_kind' => ['nullable', 'string', Rule::in(array_column(StockConversionType::cases(), 'value'))],
            'conversion_mode' => ['nullable', 'string', Rule::in(array_column(StockConversionMode::cases(), 'value'))],
            'conversion_type' => ['nullable', 'string', Rule::in(['all', 'intra', 'outgoing', 'incoming', 'incoming_requests'])],
            'initiation_type' => ['nullable', 'string', Rule::in(array_column(StockInitiationType::cases(), 'value'))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort' => ['nullable', 'string', Rule::in(['conversion_number', 'created_at', 'status', 'conversion_mode'])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
