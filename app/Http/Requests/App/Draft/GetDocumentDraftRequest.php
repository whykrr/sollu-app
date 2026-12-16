<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Draft;

use App\Enums\DraftDocumentTypeEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class GetDocumentDraftRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tab' => ['nullable', 'string', Rule::in(['mine', 'handed_over', 'team'])],
            'document_type' => ['nullable', 'string', Rule::in(DraftDocumentTypeEnum::values())],
            'outlet_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
            'highlight' => ['nullable', 'uuid'],
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', 'in:asc,desc'],
            'perpage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
