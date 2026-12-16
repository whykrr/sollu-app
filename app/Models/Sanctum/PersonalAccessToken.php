<?php

declare(strict_types=1);

namespace App\Models\Sanctum;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    public const CACHE_TTL_SECONDS = 600;

    public const EPOCH_TTL_SECONDS = 2592000; // 30 days

    protected $table = 'personal_access_tokens';

    protected static function booted(): void
    {
        static::saved(function (self $token): void {
            if ($token->wasRecentlyCreated || $token->wasChanged(['token', 'abilities', 'expires_at', 'tokenable_id', 'tokenable_type'])) {
                self::forgetTokenCache((string) $token->id);
            }
        });

        static::deleted(function (self $token): void {
            self::forgetTokenCache((string) $token->id);
        });
    }

    /**
     * Find the token instance matching the given token with Redis read-through caching.
     *
     * @param  string  $token
     * @return static|null
     */
    public static function findToken($token)
    {
        if (! is_string($token) || $token === '') {
            return null;
        }

        if (! str_contains($token, '|')) {
            return parent::findToken($token);
        }

        [$id, $plainTextToken] = explode('|', $token, 2);

        if ($id === '' || ! ctype_digit($id) || $plainTextToken === '') {
            return null;
        }

        $tokenHash = hash('sha256', $plainTextToken);
        $cacheKey = self::tokenCacheKey($id);

        try {
            $cached = Cache::get($cacheKey);
        } catch (\Throwable) {
            $cached = null;
        }

        if (is_array($cached) && isset($cached['attributes'], $cached['epoch'])) {
            $attrs = $cached['attributes'];
            $currentEpoch = self::getTokenableEpoch(
                (string) ($attrs['tokenable_type'] ?? ''),
                (string) ($attrs['tokenable_id'] ?? '')
            );

            if ($cached['epoch'] === $currentEpoch) {
                if (! hash_equals((string) ($attrs['token'] ?? ''), $tokenHash)) {
                    return null;
                }

                return self::hydrateFromCache($cached);
            }

            self::forgetTokenCache($id);
        }

        /** @var static|null $instance */
        $instance = static::query()->with('tokenable')->find($id);
        if (! $instance || ! hash_equals((string) $instance->token, $tokenHash)) {
            return null;
        }

        self::putTokenCache($instance);

        return $instance;
    }

    /**
     * Invalidate all cached tokens belonging to a tokenable model (handles bulk tokens()->delete()).
     */
    public static function invalidateForTokenable(Model $tokenable): void
    {
        $epochKey = self::epochCacheKey($tokenable->getMorphClass(), (string) $tokenable->getKey());

        try {
            Cache::put($epochKey, Str::uuid()->toString(), self::EPOCH_TTL_SECONDS);
        } catch (\Throwable) {
            // Ignore cache failures so token revocation in DB always succeeds
        }
    }

    public static function forgetTokenCache(string $tokenId): void
    {
        if ($tokenId === '') {
            return;
        }

        try {
            Cache::forget(self::tokenCacheKey($tokenId));
        } catch (\Throwable) {
            // Ignore cache failures
        }
    }

    protected static function putTokenCache(self $instance): void
    {
        $tokenable = $instance->relationLoaded('tokenable') ? $instance->getRelation('tokenable') : null;
        $tokenableType = (string) $instance->tokenable_type;
        $tokenableId = (string) $instance->tokenable_id;

        $payload = [
            'attributes' => $instance->getAttributes(),
            'epoch' => self::getTokenableEpoch($tokenableType, $tokenableId),
            'tokenable' => $tokenable instanceof Model ? [
                'class' => $tokenable::class,
                'attributes' => $tokenable->getAttributes(),
            ] : null,
        ];

        try {
            Cache::put(self::tokenCacheKey((string) $instance->id), $payload, self::CACHE_TTL_SECONDS);
        } catch (\Throwable) {
            // Ignore cache write errors
        }
    }

    /**
     * @param  array<string, mixed>  $cached
     */
    protected static function hydrateFromCache(array $cached): ?self
    {
        $instance = new static;
        $instance->setRawAttributes($cached['attributes'], true);
        $instance->exists = true;
        $instance->wasRecentlyCreated = false;

        $tokenableData = $cached['tokenable'] ?? null;
        if (is_array($tokenableData) && isset($tokenableData['class'], $tokenableData['attributes'])) {
            $tokenableClass = $tokenableData['class'];
            if (is_string($tokenableClass) && is_subclass_of($tokenableClass, Model::class)) {
                /** @var Model $tokenable */
                $tokenable = new $tokenableClass;
                $tokenable->setRawAttributes($tokenableData['attributes'], true);
                $tokenable->exists = true;
                $tokenable->wasRecentlyCreated = false;
                $instance->setRelation('tokenable', $tokenable);
            }
        }

        return $instance;
    }

    protected static function getTokenableEpoch(string $tokenableType, string $tokenableId): string
    {
        if ($tokenableType === '' || $tokenableId === '') {
            return '0';
        }

        $key = self::epochCacheKey($tokenableType, $tokenableId);

        try {
            $epoch = Cache::get($key);
            if (is_string($epoch) && $epoch !== '') {
                return $epoch;
            }

            $epoch = '1';
            Cache::put($key, $epoch, self::EPOCH_TTL_SECONDS);

            return $epoch;
        } catch (\Throwable) {
            return '0';
        }
    }

    protected static function tokenCacheKey(string $tokenId): string
    {
        return "sanctum:token:{$tokenId}";
    }

    protected static function epochCacheKey(string $tokenableType, string $tokenableId): string
    {
        return "sanctum:tokenable_epoch:{$tokenableType}:{$tokenableId}";
    }
}
