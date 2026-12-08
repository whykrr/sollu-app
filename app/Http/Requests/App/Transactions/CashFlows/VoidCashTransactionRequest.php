<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\CashFlows;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class VoidCashTransactionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::CASH_FLOW_VOID->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
