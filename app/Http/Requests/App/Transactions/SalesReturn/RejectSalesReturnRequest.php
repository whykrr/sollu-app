<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\SalesReturn;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class RejectSalesReturnRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::SALES_RETURN_VALIDATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
