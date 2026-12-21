<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Models\User;
use App\Models\UserRememberToken;
use App\Support\Auth\UserAgentParser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RememberTokenService
{
    public const int DEFAULT_REMEMBER_MINUTES = 43200;

    public const int DEFAULT_ABSOLUTE_MAX_DAYS = 90;

    public const int DEFAULT_MAX_DEVICES = 10;

    public const int DEFAULT_GRACE_SECONDS = 20;

    public function __construct(
        protected ActivityLoggerInterface $auditLogger
    ) {}

    /**
     * Issue a new split-token for a device and enforce max active devices (FIFO eviction).
     *
     * @return array{record: UserRememberToken, plainToken: string}
     */
    public function issue(
        Authenticatable $user,
        string $guard,
        ?Request $request = null,
        int $rememberMinutes = self::DEFAULT_REMEMBER_MINUTES,
        int $absoluteMaxDays = self::DEFAULT_ABSOLUTE_MAX_DAYS,
        int $maxDevices = self::DEFAULT_MAX_DEVICES
    ): array {
        $selector = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $validatorHash = hash('sha256', $validator);

        $now = now();
        $absoluteExpiresAt = $now->copy()->addDays(max(1, $absoluteMaxDays));
        $candidateExpiresAt = $now->copy()->addMinutes(max(1, $rememberMinutes));
        $expiresAt = $candidateExpiresAt->lt($absoluteExpiresAt) ? $candidateExpiresAt : $absoluteExpiresAt;

        $meta = UserAgentParser::parse($request?->userAgent());

        $evictedIds = [];

        /** @var UserRememberToken $record */
        $record = DB::transaction(function () use (
            $user,
            $guard,
            $selector,
            $validatorHash,
            $meta,
            $request,
            $now,
            $expiresAt,
            $absoluteExpiresAt,
            $maxDevices,
            &$evictedIds
        ): UserRememberToken {
            $token = UserRememberToken::query()->create([
                'authenticatable_type' => $user::class,
                'authenticatable_id' => (string) $user->getAuthIdentifier(),
                'guard_name' => $guard,
                'selector' => $selector,
                'validator_hash' => $validatorHash,
                'device_name' => $meta['device_name'],
                'browser' => $meta['browser'],
                'platform' => $meta['platform'],
                'device_type' => $meta['device_type'],
                'ip_address' => $request?->ip(),
                'user_agent' => $meta['user_agent'],
                'last_used_at' => $now,
                'expires_at' => $expiresAt,
                'absolute_expires_at' => $absoluteExpiresAt,
            ]);

            $limit = max(1, $maxDevices);
            $activeIds = UserRememberToken::query()
                ->forOwner($user, $guard)
                ->active()
                ->orderByDesc('last_used_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->pluck('id')
                ->all();

            if (count($activeIds) > $limit) {
                $evictedIds = array_slice($activeIds, $limit);

                UserRememberToken::query()
                    ->whereIn('id', $evictedIds)
                    ->update(['revoked_at' => $now]);
            }

            return $token;
        });

        foreach ($evictedIds as $evictedId) {
            $this->markTokenRevoked((string) $evictedId);
        }

        return [
            'record' => $record,
            'plainToken' => "{$selector}:{$validator}",
        ];
    }

    /**
     * Parse a "selector:validator" split token string.
     *
     * @return array{selector: string, validator: string}|null
     */
    public function parsePlainToken(string $plainToken): ?array
    {
        if (! str_contains($plainToken, ':')) {
            return null;
        }

        $parts = explode(':', $plainToken, 3);
        if (count($parts) !== 2) {
            return null;
        }

        [$selector, $validator] = $parts;

        if (
            strlen($selector) < 16
            || strlen($validator) < 32
            || ! ctype_xdigit($selector)
            || ! ctype_xdigit($validator)
        ) {
            return null;
        }

        return [
            'selector' => $selector,
            'validator' => $validator,
        ];
    }

    /**
     * Verify a split-token, detect replay/theft outside grace window, and rotate on normal match.
     *
     * @param  callable(UserRememberToken): ?Authenticatable  $verifyUserAndPassword
     * @return array{user: Authenticatable, record: UserRememberToken, newPlainToken: ?string}|null
     */
    public function verifyAndRotate(
        string $selector,
        string $validator,
        string $guard,
        ?Request $request,
        int $rememberMinutes,
        int $graceSeconds,
        callable $verifyUserAndPassword
    ): ?array {
        $incomingHash = hash('sha256', $validator);
        $revokedIdToCache = null;
        $theftRecord = null;
        $theftUser = null;

        /** @var array{user: Authenticatable, record: UserRememberToken, newPlainToken: ?string}|null $outcome */
        $outcome = DB::transaction(function () use (
            $selector,
            $incomingHash,
            $guard,
            $request,
            $rememberMinutes,
            $graceSeconds,
            $verifyUserAndPassword,
            &$revokedIdToCache,
            &$theftRecord,
            &$theftUser
        ): ?array {
            /** @var UserRememberToken|null $record */
            $record = UserRememberToken::query()
                ->where('selector', $selector)
                ->where('guard_name', $guard)
                ->lockForUpdate()
                ->first();

            if (! $record || ! $record->isActive()) {
                return null;
            }

            $now = now();

            // 1. Primary validator matches -> verify user & password HMAC, then rotate
            if (hash_equals($record->validator_hash, $incomingHash)) {
                $user = $verifyUserAndPassword($record);

                if (! $user) {
                    $record->revoked_at = $now;
                    $record->save();
                    $revokedIdToCache = (string) $record->id;

                    return null;
                }

                $newValidator = bin2hex(random_bytes(32));
                $newValidatorHash = hash('sha256', $newValidator);

                $candidateExpiry = $now->copy()->addMinutes(max(1, $rememberMinutes));
                $newExpiresAt = $candidateExpiry->lt($record->absolute_expires_at)
                    ? $candidateExpiry
                    : $record->absolute_expires_at;

                $record->previous_validator_hash = $record->validator_hash;
                $record->previous_validator_expires_at = $now->copy()->addSeconds(max(0, $graceSeconds));
                $record->validator_hash = $newValidatorHash;
                $record->last_used_at = $now;
                $record->expires_at = $newExpiresAt;

                if ($request) {
                    $record->ip_address = $request->ip() ?? $record->ip_address;
                    $rawUa = trim((string) ($request->userAgent() ?? ''));
                    if ($rawUa !== '') {
                        $meta = UserAgentParser::parse($rawUa);
                        $record->device_name = $meta['device_name'];
                        $record->browser = $meta['browser'];
                        $record->platform = $meta['platform'];
                        $record->device_type = $meta['device_type'];
                        $record->user_agent = $meta['user_agent'];
                    }
                }

                $record->save();

                return [
                    'user' => $user,
                    'record' => $record,
                    'newPlainToken' => "{$record->selector}:{$newValidator}",
                ];
            }

            // 2. Previous validator matches within concurrency grace window -> allow without re-rotating
            if (
                ! empty($record->previous_validator_hash)
                && $record->previous_validator_expires_at !== null
                && $record->previous_validator_expires_at->isFuture()
                && hash_equals($record->previous_validator_hash, $incomingHash)
            ) {
                $user = $verifyUserAndPassword($record);

                if (! $user) {
                    $record->revoked_at = $now;
                    $record->save();
                    $revokedIdToCache = (string) $record->id;

                    return null;
                }

                $record->last_used_at = $now;
                $record->save();

                return [
                    'user' => $user,
                    'record' => $record,
                    'newPlainToken' => null,
                ];
            }

            // 3. Validator mismatch outside grace window -> Theft / Replay detected!
            $record->revoked_at = $now;
            $record->save();

            $revokedIdToCache = (string) $record->id;
            $theftRecord = $record;
            $theftUser = $record->authenticatable_type === User::class
                ? User::query()->find($record->authenticatable_id)
                : null;

            return null;
        });

        if ($revokedIdToCache !== null) {
            $this->markTokenRevoked($revokedIdToCache);
        }

        if ($theftRecord !== null) {
            $this->recordTheftDetection($theftRecord, $theftUser, $request);
        }

        return $outcome;
    }

    /**
     * Rotate validator for the current device (used after self-service password change)
     * and clear previous validator immediately so old tokens cannot be replayed.
     */
    public function rotateForCurrentDevice(
        UserRememberToken $record,
        int $rememberMinutes = self::DEFAULT_REMEMBER_MINUTES
    ): string {
        $newValidator = bin2hex(random_bytes(32));
        $now = now();
        $candidateExpiry = $now->copy()->addMinutes(max(1, $rememberMinutes));
        $newExpiresAt = $candidateExpiry->lt($record->absolute_expires_at)
            ? $candidateExpiry
            : $record->absolute_expires_at;

        $record->previous_validator_hash = null;
        $record->previous_validator_expires_at = null;
        $record->validator_hash = hash('sha256', $newValidator);
        $record->last_used_at = $now;
        $record->expires_at = $newExpiresAt;
        $record->save();

        return "{$record->selector}:{$newValidator}";
    }

    /**
     * Revoke a single remember token and flag it in cache for instant session termination.
     */
    public function revokeToken(UserRememberToken $record): void
    {
        if ($record->revoked_at === null) {
            $record->revoked_at = now();
            $record->save();
        }

        $this->markTokenRevoked((string) $record->id);
    }

    /**
     * Revoke a single remember token by ID scoped to a guard.
     */
    public function revokeById(string $tokenId, string $guard, ?Authenticatable $owner = null): bool
    {
        $query = UserRememberToken::query()
            ->where('id', $tokenId)
            ->where('guard_name', $guard);

        if ($owner !== null) {
            $query->forOwner($owner, $guard);
        }

        /** @var UserRememberToken|null $record */
        $record = $query->first();

        if (! $record) {
            return false;
        }

        $this->revokeToken($record);

        return true;
    }

    /**
     * Revoke a single remember token by selector scoped to a guard.
     */
    public function revokeBySelector(string $selector, string $guard): void
    {
        /** @var UserRememberToken|null $record */
        $record = UserRememberToken::query()
            ->where('selector', $selector)
            ->where('guard_name', $guard)
            ->first();

        if ($record) {
            $this->revokeToken($record);
        }
    }

    /**
     * Revoke 100% of remember tokens and active HTTP sessions for a user on a guard.
     */
    public function revokeAll(Authenticatable $user, string $guard): int
    {
        $now = now();

        $tokenIds = UserRememberToken::query()
            ->forOwner($user, $guard)
            ->whereNull('revoked_at')
            ->pluck('id')
            ->all();

        $count = 0;
        if (! empty($tokenIds)) {
            $count = UserRememberToken::query()
                ->whereIn('id', $tokenIds)
                ->update(['revoked_at' => $now]);

            foreach ($tokenIds as $tokenId) {
                $this->markTokenRevoked((string) $tokenId);
            }
        }

        $this->bumpRevokeBefore($guard, (string) $user->getAuthIdentifier());

        return $count;
    }

    /**
     * Revoke all remember tokens and active HTTP sessions for a user on a guard except the specified token.
     */
    public function revokeAllExcept(Authenticatable $user, string $guard, ?string $exceptTokenId): int
    {
        $now = now();

        $query = UserRememberToken::query()
            ->forOwner($user, $guard)
            ->whereNull('revoked_at');

        if (! empty($exceptTokenId)) {
            $query->where('id', '!=', $exceptTokenId);
        }

        $tokenIds = $query->pluck('id')->all();

        $count = 0;
        if (! empty($tokenIds)) {
            $count = UserRememberToken::query()
                ->whereIn('id', $tokenIds)
                ->update(['revoked_at' => $now]);

            foreach ($tokenIds as $tokenId) {
                $this->markTokenRevoked((string) $tokenId);
            }
        }

        $this->bumpRevokeBefore($guard, (string) $user->getAuthIdentifier());

        return $count;
    }

    /**
     * List active remembered devices for a user on a guard, ordered by most recent usage.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listActiveDevices(Authenticatable $user, string $guard, ?string $currentTokenId = null): Collection
    {
        return UserRememberToken::query()
            ->forOwner($user, $guard)
            ->active()
            ->orderByDesc('last_used_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(static function (UserRememberToken $token) use ($currentTokenId): array {
                return [
                    'id' => $token->id,
                    'device_name' => $token->device_name ?? 'Perangkat tidak dikenal',
                    'browser' => $token->browser ?? 'Browser',
                    'platform' => $token->platform ?? 'Perangkat',
                    'device_type' => $token->device_type ?? 'desktop',
                    'ip_address' => $token->ip_address,
                    'last_used_at' => $token->last_used_at?->toIso8601String(),
                    'created_at' => $token->created_at?->toIso8601String(),
                    'expires_at' => $token->expires_at?->toIso8601String(),
                    'is_current' => $currentTokenId !== null && $token->id === $currentTokenId,
                ];
            })
            ->values();
    }

    /**
     * Check via O(1) cache lookup whether the current HTTP session has been revoked.
     */
    public function isSessionRevoked(
        string $guard,
        string $userId,
        ?string $tokenId,
        ?int $sessionIssuedAtMs
    ): bool {
        if (! empty($tokenId) && Cache::get(self::revokedTokenCacheKey($tokenId)) === true) {
            return true;
        }

        $revokeBefore = Cache::get(self::revokeBeforeCacheKey($guard, $userId));

        if ($revokeBefore !== null) {
            if ($sessionIssuedAtMs === null || $sessionIssuedAtMs <= (int) $revokeBefore) {
                return true;
            }
        }

        return false;
    }

    public function getRevokeBefore(string $guard, string $userId): ?int
    {
        $value = Cache::get(self::revokeBeforeCacheKey($guard, $userId));

        return $value !== null ? (int) $value : null;
    }

    public function markTokenRevoked(string $tokenId): void
    {
        Cache::put(
            self::revokedTokenCacheKey($tokenId),
            true,
            $this->revocationCacheTtlSeconds()
        );
    }

    public function bumpRevokeBefore(string $guard, string $userId): int
    {
        $key = self::revokeBeforeCacheKey($guard, $userId);
        $current = (int) Cache::get($key, 0);
        $timestampMs = max($this->nowMs(), $current + 1);

        Cache::put($key, $timestampMs, $this->revocationCacheTtlSeconds());

        return $timestampMs;
    }

    public function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    public function revocationCacheTtlSeconds(): int
    {
        $sessionMinutes = max(1, (int) config('session.lifetime', 120));

        return max(3600, ($sessionMinutes + 30) * 60);
    }

    public static function revokedTokenCacheKey(string $tokenId): string
    {
        return "auth:revoked_token:{$tokenId}";
    }

    public static function revokeBeforeCacheKey(string $guard, string $userId): string
    {
        return "auth:revoke_before:{$guard}:{$userId}";
    }

    private function recordTheftDetection(UserRememberToken $record, ?User $user, ?Request $request): void
    {
        Log::warning('Remember token replay/theft detected and revoked', [
            'token_id' => $record->id,
            'guard' => $record->guard_name,
            'authenticatable_type' => $record->authenticatable_type,
            'authenticatable_id' => $record->authenticatable_id,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);

        if (! $user instanceof User) {
            return;
        }

        try {
            $this->auditLogger->log(
                module: AuditModuleEnum::AUTH->value,
                action: 'auth.remember_token_theft_detected',
                description: "Terdeteksi penggunaan ulang token ingat saya tidak valid pada perangkat {$record->device_name}. Token perangkat tersebut otomatis dicabut.",
                subject: $user,
                causer: $user,
                properties: [
                    'token_id' => $record->id,
                    'guard' => $record->guard_name,
                    'device_name' => $record->device_name,
                    'ip_address' => $request?->ip(),
                ],
                businessId: $user->business_id
            );
        } catch (\Throwable $e) {
            Log::error('Failed to record remember token theft audit log', [
                'token_id' => $record->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
