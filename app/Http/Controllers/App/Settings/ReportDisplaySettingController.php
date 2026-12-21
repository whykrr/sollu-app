<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Settings;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Settings\UpdateReportVisibilityRequest;
use App\Models\Business;
use App\Models\User;
use App\Services\App\Settings\ReportVisibilityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReportDisplaySettingController extends Controller
{
    public function __construct(
        protected ActivityLoggerInterface $auditLogger,
        protected ReportVisibilityService $visibilityService
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $business = $user->business_id ? Business::findCached((string) $user->business_id) : null;
        $canManageBusiness = (bool) $user->is_root_user;

        $requestedTab = (string) $request->query('tab', 'user');
        $activeTab = ($canManageBusiness && $requestedTab === 'business') ? 'business' : 'user';

        return Inertia::render('Settings/ReportDisplay/Index', [
            'groups' => ReportVisibilityKeyEnum::grouped(),
            'userOverrides' => (object) $this->visibilityService->getUserOverrides($user),
            'businessDefaults' => (object) $this->visibilityService->getBusinessDefaults($business),
            'resolvedBusinessDefaults' => $this->visibilityService->resolveBusinessDefaultMap($business),
            'effectiveVisibility' => $this->visibilityService->resolveEffectiveMap($user),
            'allowedMap' => $this->visibilityService->buildAllowedMapForUser($user),
            'isUserCustomized' => $this->visibilityService->isUserCustomized($user),
            'isBusinessCustomized' => $canManageBusiness && $this->visibilityService->isBusinessCustomized($business),
            'canManageBusiness' => $canManageBusiness,
            'activeTab' => $activeTab,
        ]);
    }

    public function updateUser(UpdateReportVisibilityRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $before = $this->visibilityService->getUserOverrides($user);
        $after = $this->visibilityService->saveUserOverrides($user, $request->validated('visibility'));

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'report_display.user_saved',
            description: 'Memperbarui preferensi pribadi tampilan laporan dan dashboard',
            subject: $user,
            causer: $user,
            businessId: $user->business_id,
            properties: [
                'old' => ['report_visibility' => $before],
                'new' => ['report_visibility' => $after],
            ]
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function resetUser(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $before = $this->visibilityService->getUserOverrides($user);

        $this->visibilityService->resetUserOverrides($user);

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'report_display.user_reset',
            description: 'Mereset preferensi pribadi tampilan laporan ke default bisnis',
            subject: $user,
            causer: $user,
            businessId: $user->business_id,
            properties: [
                'old' => ['report_visibility' => $before],
                'new' => ['report_visibility' => null],
            ]
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Preferensi tampilan laporan Anda berhasil dikembalikan ke default bisnis.'
        );
    }

    public function updateBusiness(UpdateReportVisibilityRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_if(! $user->is_root_user, 403);

        /** @var Business $business */
        $business = Business::findOrFail($user->business_id);
        $before = $this->visibilityService->getBusinessDefaults($business);
        $after = $this->visibilityService->saveBusinessDefaults($business, $request->validated('visibility'));

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'report_display.business_saved',
            description: 'Memperbarui pengaturan default bisnis tampilan laporan dan dashboard',
            subject: $business,
            causer: $user,
            businessId: $business->id,
            properties: [
                'old' => ['report_visibility' => $before],
                'new' => ['report_visibility' => $after],
            ]
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::UPDATE_SUCCESS
        );
    }

    public function resetBusiness(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_if(! $user->is_root_user, 403);

        /** @var Business $business */
        $business = Business::findOrFail($user->business_id);
        $before = $this->visibilityService->getBusinessDefaults($business);

        $this->visibilityService->resetBusinessDefaults($business);

        $this->auditLogger->log(
            module: AuditModuleEnum::SETTINGS->value,
            action: 'report_display.business_reset',
            description: 'Mereset pengaturan default bisnis tampilan laporan ke standar awal',
            subject: $business,
            causer: $user,
            businessId: $business->id,
            properties: [
                'old' => ['report_visibility' => $before],
                'new' => ['report_visibility' => null],
            ]
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Default bisnis tampilan laporan berhasil direset ke standar.'
        );
    }
}
