<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Draft;

use App\Services\App\Draft\DocumentDraftService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDocumentDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Deliberately ZERO domain form validation on `payload` — any partial/empty draft is accepted.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'outlet_id' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:180'],
            'schema_version' => ['nullable', 'integer', 'min:1', 'max:100'],
            'summary_meta' => ['nullable', 'array'],
            'payload' => [
                'present',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $encoded = json_encode($value);
                    if ($encoded === false || strlen($encoded) > DocumentDraftService::MAX_PAYLOAD_BYTES) {
                        $fail('Ukuran data draf melebihi batas maksimal 1 MB.');
                    }
                },
            ],
        ];
    }
}
