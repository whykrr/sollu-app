<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Concerns;

use App\Enums\DraftDocumentTypeEnum;
use App\Services\App\Draft\DocumentDraftService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

trait ConsumesDocumentDraft
{
    protected function consumeDraftIfPresent(Request $request, DraftDocumentTypeEnum $type): void
    {
        $draftId = $request->input('draft_id');
        if (is_string($draftId) && Str::isUuid($draftId) && $request->user()) {
            app(DocumentDraftService::class)->consumeOnPublish($draftId, $request->user(), $type);
        }
    }
}
