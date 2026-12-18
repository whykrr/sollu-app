<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PushSyncV2Request extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'batch_id' => ['nullable', 'uuid'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'operations' => ['required', 'array', 'min:1', 'max:50'],
            'operations.*.idempotency_key' => ['required', 'string', 'max:100'],
            'operations.*.type' => [
                'required',
                'string',
                Rule::in([
                    'shift.open',
                    'shift.close',
                    'shift.cash_log',
                    'shift.cash_log.update',
                    'shift.cash_log.delete',
                    'transaction.create',
                    'transaction.void',
                    'transaction.payment_update',
                    'pos.audit_event',
                    'stock_adjustment.create',
                    'stock_adjustment.update',
                    'stock_adjustment.delete',
                    'stock_conversion.create',
                    'stock_conversion.update',
                    'stock_conversion.delete',
                    'document_draft.upsert',
                    'document_draft.delete',
                ]),
            ],
            'operations.*.entity_id' => ['required', 'uuid'],
            'operations.*.occurred_at' => ['required', 'date'],
            'operations.*.payload' => ['required', 'array'],
        ];
    }
}
