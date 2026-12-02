<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\User;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Events\User\BusinessRegistered;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\User\RegisterRequest;
use App\Models\BusinessType;
use App\Notifications\WelcomeUser;
use App\Services\App\User\RegisterBusinessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Response;

class RegisterController extends Controller
{
    public function __construct(
        protected RegisterBusinessService $registerBusinessService
    ) {}

    public function index(): Response
    {
        $businessTypes = BusinessType::getAllCached()
            ->where('is_visible', true)
            ->values()
            ->map(function ($row): array {
                return [
                    'value' => $row->id,
                    'label' => $row->name,
                    'code' => $row->code,
                ];
            });

        return inertia('User/Register', [
            'business_types' => $businessTypes,
        ]);
    }

    public function store(RegisterRequest $request): RedirectResponse
    {
        $result = $this->registerBusinessService->execute($request->validated());

        Auth::guard('business')->login($result['user']);

        $result['user']->sendEmailVerificationNotification();
        $result['user']->notify(new WelcomeUser);

        BusinessRegistered::dispatch($result['business'], $result['user'], $result['outlet']);

        return redirect()->route('verification.notice')->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::REGISTER_SUCCESS
        );
    }
}
