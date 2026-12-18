<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\Consumption;

use App\Enums\PermissionEnum;
use App\Enums\StockConsumptionCategory;
use App\Enums\StockConsumptionStatus;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Models\Business;
use App\Models\Inventory\StockConsumption;
use App\Services\App\Inventory\InventorySodService;
use Illuminate\Validation\Rule;

class UpdateStockConsumptionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $routeVal = $this->route('consumption');
        $model = $routeVal instanceof StockConsumption
            ? $routeVal
            : ($routeVal ? StockConsumption::query()->where('business_id', $user->business_id)->find($routeVal) : null);

        if ($model && $model->status === StockConsumptionStatus::Rejected) {
            return app(InventorySodService::class)->canEditRejectedDocument(
                $user,
                $model->created_by,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE,
                PermissionEnum::INVENTORY_CONSUMPTION_UPDATE,
                Business::findCached((string) $user->business_id) ?? $user->business,
            );
        }

        return $user->can(PermissionEnum::INVENTORY_CONSUMPTION_UPDATE->value);
    }

    public function rules(): array
    {
        return [
            'outlet_id' => ['nullable', 'uuid'],
            'consumption_date' => ['nullable', 'date'],
            'category' => ['required', Rule::in(StockConsumptionCategory::values())],
            'recipient_name' => ['nullable', 'string', 'max:150'],
            'department_name' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_draft' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid'],
            'items.*.qty' => ['required', 'numeric', 'min:0.0001'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
