<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\UserRememberToken;
use App\Services\Auth\RememberTokenService;
use DateTimeInterface;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Timebox;
use Symfony\Component\HttpFoundation\Request;

class MultiDeviceSessionGuard extends SessionGuard
{
    public function __construct(
        string $name,
        UserProvider $provider,
        Session $session,
        protected RememberTokenService $rememberTokenService,
        ?Request $request = null,
        ?Timebox $timebox = null,
        bool $rehashOnLogin = true,
        int $timeboxDuration = 200000,
        ?string $hashKey = null,
        protected int $absoluteMaxDays = RememberTokenService::DEFAULT_ABSOLUTE_MAX_DAYS,
        protected int $maxDevices = RememberTokenService::DEFAULT_MAX_DEVICES,
        protected int $rotationGraceSeconds = RememberTokenService::DEFAULT_GRACE_SECONDS,
    ) {
        parent::__construct(
            $name,
            $provider,
            $session,
            $request,
            $timebox,
            $rehashOnLogin,
            $timeboxDuration,
            $hashKey,
        );
    }

    /**
     * Log a user into the application with multi-device split-token support.
     *
     * @param  bool  $remember
     */
    public function login(AuthenticatableContract $user, $remember = false): void
    {
        $this->updateSession($user->getAuthIdentifier());

        if ($remember) {
            $issued = $this->rememberTokenService->issue(
                user: $user,
                guard: $this->name,
                request: $this->request,
                rememberMinutes: $this->getRememberDuration(),
                absoluteMaxDays: $this->absoluteMaxDays,
                maxDevices: $this->maxDevices,
            );

            $this->session->put($this->getRememberTokenSessionKey(), $issued['record']->id);

            $this->queueMultiDeviceRecallerCookie(
                $user,
                $issued['plainToken'],
                $issued['record']->expires_at
            );
        } else {
            // Ensure no stale recaller cookie from a previous remembered session stays in this browser
            $this->revokeAndClearExistingRecallerCookie();
            $this->session->forget($this->getRememberTokenSessionKey());
        }

        $this->fireLoginEvent($user, (bool) $remember);

        $this->setUser($user);
    }

    /**
     * Update the session with the given ID, issue timestamp, and regenerate the session ID.
     *
     * @param  string|int  $id
     */
    protected function updateSession($id): void
    {
        parent::updateSession($id);

        $this->bumpCurrentSessionIssuedAt((string) $id);
    }

    /**
     * Pull a user from the repository using the multi-device split-token recaller cookie.
     *
     * @param  Recaller  $recaller
     * @return AuthenticatableContract|null
     */
    protected function userFromRecaller($recaller)
    {
        if (! $recaller->valid() || $this->recallAttempted) {
            return null;
        }

        $this->recallAttempted = true;

        $parsed = $this->rememberTokenService->parsePlainToken($recaller->token());

        if ($parsed === null) {
            $this->viaRemember = false;
            $this->clearRecallerCookie();

            return null;
        }

        $outcome = $this->rememberTokenService->verifyAndRotate(
            selector: $parsed['selector'],
            validator: $parsed['validator'],
            guard: $this->name,
            request: $this->request,
            rememberMinutes: $this->getRememberDuration(),
            graceSeconds: $this->rotationGraceSeconds,
            verifyUserAndPassword: function (UserRememberToken $record) use ($recaller): ?AuthenticatableContract {
                if ((string) $record->authenticatable_id !== (string) $recaller->id()) {
                    return null;
                }

                $user = $this->provider->retrieveById($recaller->id());

                if (! $user || $user::class !== $record->authenticatable_type) {
                    return null;
                }

                if ($this->name !== 'business' && isset($user->status) && $user->getAttribute('status') !== 'active') {
                    return null;
                }

                $userPassword = (string) $user->getAuthPassword();

                if ($userPassword === '') {
                    return null;
                }

                $recallerHash = $recaller->hash();

                if (
                    ! hash_equals($this->hashPasswordForCookie($userPassword), $recallerHash)
                    && ! hash_equals($userPassword, $recallerHash)
                ) {
                    return null;
                }

                return $user;
            }
        );

        if ($outcome === null) {
            $this->viaRemember = false;
            $this->clearRecallerCookie();

            return null;
        }

        $this->viaRemember = true;
        $this->session->put($this->getRememberTokenSessionKey(), $outcome['record']->id);

        if ($outcome['newPlainToken'] !== null) {
            $this->queueMultiDeviceRecallerCookie(
                $outcome['user'],
                $outcome['newPlainToken'],
                $outcome['record']->expires_at
            );
        }

        return $outcome['user'];
    }

    /**
     * Log the user out on the current device only without cycling other devices' tokens.
     */
    public function logout(): void
    {
        $user = $this->user();
        $tokenId = $this->getCurrentRememberTokenId();
        $recaller = $this->recaller();

        $this->clearUserDataFromStorage();
        $this->session->forget([
            $this->getRememberTokenSessionKey(),
            $this->getSessionIssuedAtKey(),
        ]);

        if ($tokenId !== null) {
            $this->rememberTokenService->revokeById($tokenId, $this->name, $user);
        } elseif ($recaller !== null && $recaller->valid()) {
            $parsed = $this->rememberTokenService->parsePlainToken($recaller->token());
            if ($parsed !== null) {
                $this->rememberTokenService->revokeBySelector($parsed['selector'], $this->name);
            }
        }

        $this->events?->dispatch(new Logout($this->name, $user));

        $this->user = null;
        $this->loggedOut = true;
    }

    /**
     * Log the user out of the application on their current device only.
     */
    public function logoutCurrentDevice(): void
    {
        $this->session->forget([
            $this->getRememberTokenSessionKey(),
            $this->getSessionIssuedAtKey(),
        ]);

        parent::logoutCurrentDevice();
    }

    /**
     * Refresh the current device's session issued_at timestamp and rotate its remember cookie
     * with the latest password HMAC (e.g. after self-service password change).
     */
    public function refreshCurrentDeviceRememberCookie(AuthenticatableContract $user): void
    {
        $this->bumpCurrentSessionIssuedAt((string) $user->getAuthIdentifier());

        $tokenId = $this->getCurrentRememberTokenId();

        if ($tokenId === null) {
            return;
        }

        /** @var UserRememberToken|null $record */
        $record = UserRememberToken::query()
            ->where('id', $tokenId)
            ->forOwner($user, $this->name)
            ->active()
            ->first();

        if (! $record) {
            $this->session->forget($this->getRememberTokenSessionKey());
            $this->clearRecallerCookie();

            return;
        }

        $newPlainToken = $this->rememberTokenService->rotateForCurrentDevice(
            $record,
            $this->getRememberDuration()
        );

        $this->queueMultiDeviceRecallerCookie($user, $newPlainToken, $record->expires_at);
    }

    public function bumpCurrentSessionIssuedAt(string $userId): void
    {
        $revokeBefore = $this->rememberTokenService->getRevokeBefore($this->name, $userId) ?? 0;
        $issuedAt = max($this->rememberTokenService->nowMs(), $revokeBefore + 1);

        $this->session->put($this->getSessionIssuedAtKey(), $issuedAt);
    }

    public function getCurrentRememberTokenId(): ?string
    {
        $id = $this->session->get($this->getRememberTokenSessionKey());

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function getCurrentSessionIssuedAt(): ?int
    {
        $issuedAt = $this->session->get($this->getSessionIssuedAtKey());

        return is_numeric($issuedAt) ? (int) $issuedAt : null;
    }

    public function getRememberTokenSessionKey(): string
    {
        return "auth_remember_token_id_{$this->name}";
    }

    public function getSessionIssuedAtKey(): string
    {
        return "auth_session_issued_at_{$this->name}";
    }

    protected function queueMultiDeviceRecallerCookie(
        AuthenticatableContract $user,
        string $plainToken,
        ?DateTimeInterface $expiresAt = null
    ): void {
        $minutes = $this->getRememberDuration();

        if ($expiresAt !== null) {
            $remainingSeconds = $expiresAt->getTimestamp() - now()->getTimestamp();
            $remainingMinutes = max(1, (int) ceil($remainingSeconds / 60));
            $minutes = min($minutes, $remainingMinutes);
        }

        $value = $user->getAuthIdentifier().'|'
            .$plainToken.'|'
            .$this->hashPasswordForCookie((string) $user->getAuthPassword());

        $this->getCookieJar()->queue(
            $this->getCookieJar()->make($this->getRecallerName(), $value, $minutes)
        );
    }

    protected function clearRecallerCookie(): void
    {
        $this->getCookieJar()->unqueue($this->getRecallerName());

        $this->getCookieJar()->queue(
            $this->getCookieJar()->forget($this->getRecallerName())
        );
    }

    protected function revokeAndClearExistingRecallerCookie(): void
    {
        $existingTokenId = $this->getCurrentRememberTokenId();
        if ($existingTokenId !== null) {
            $this->rememberTokenService->revokeById($existingTokenId, $this->name);
        }

        $recaller = $this->recaller();
        if ($recaller !== null) {
            if ($recaller->valid()) {
                $parsed = $this->rememberTokenService->parsePlainToken($recaller->token());
                if ($parsed !== null) {
                    $this->rememberTokenService->revokeBySelector($parsed['selector'], $this->name);
                }
            }

            $this->clearRecallerCookie();
        }
    }
}
