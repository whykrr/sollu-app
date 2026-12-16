<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Draft;

use Illuminate\Foundation\Http\FormRequest;

class AssignDocumentDraftRequest extends FormRequest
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
            'assignee_id' => ['required', 'uuid'],
            'handover_note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'assignee_id.required' => 'Pilih penerima serah terima draf terlebih dahulu.',
            'assignee_id.uuid' => 'Penerima draf tidak valid.',
            'handover_note.max' => 'Catatan serah terima maksimal 500 karakter.',
        ];
    }
}
