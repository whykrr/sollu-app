<?php

namespace App\Services\App\Outlet;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Models\Outlet;
use App\Models\OutletAuditLog;
use App\Models\User;
use App\Services\Core\ImageOptimizerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class UpdateOutletService
{
    protected ActivityLoggerInterface $auditLogger;

    protected ImageOptimizerService $imageOptimizerService;

    public function __construct(
        ?ActivityLoggerInterface $auditLogger = null,
        ?ImageOptimizerService $imageOptimizerService = null,
    ) {
        $this->auditLogger = $auditLogger ?? app(ActivityLoggerInterface::class);
        $this->imageOptimizerService = $imageOptimizerService ?? app(ImageOptimizerService::class);
    }

    public function execute(
        Outlet $outlet,
        array $data,
        User $user,
        ?UploadedFile $logoFile = null,
        bool $removeLogo = false,
    ): Outlet {
        return DB::transaction(function () use ($outlet, $data, $user, $logoFile, $removeLogo) {
            $oldData = $outlet->toArray();
            $oldLogoUrl = $outlet->logo_url;

            if ($logoFile !== null) {
                $path = $this->imageOptimizerService->optimizeAndStore(
                    $logoFile,
                    'outlets/image',
                    'logo'
                );
                $data['logo_url'] = Storage::url($path);
            } elseif ($removeLogo) {
                $data['logo_url'] = null;
            }

            $outlet->update($data);

            if (($logoFile !== null || $removeLogo) && $oldLogoUrl) {
                $this->imageOptimizerService->delete($oldLogoUrl);
            }

            // Audit log
            OutletAuditLog::create([
                'outlet_id' => $outlet->id,
                'user_id' => $user->id,
                'action' => 'updated',
                'metadata' => ['old' => $oldData, 'new' => $data],
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::SETTINGS->value,
                action: 'outlet.updated',
                description: "Memperbarui informasi cabang outlet: {$outlet->name}",
                subject: $outlet,
                causer: $user,
                businessId: $user->business_id,
                outletId: $outlet->id,
                properties: [
                    'old' => $oldData,
                    'new' => $data,
                ]
            );

            return $outlet;
        });
    }
}
