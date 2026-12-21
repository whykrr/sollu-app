<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class UserRememberToken extends Model
{
    use HasUuids;

    protected $fillable = [
        'authenticatable_type',
        'authenticatable_id',
        'guard_name',
        'selector',
        'validator_hash',
        'previous_validator_hash',
        'previous_validator_expires_at',
        'device_name',
        'browser',
        'platform',
        'device_type',
        'ip_address',
        'user_agent',
        'last_used_at',
        'expires_at',
        'absolute_expires_at',
        'revoked_at',
    ];

    protected $hidden = [
        'selector',
        'validator_hash',
        'previous_validator_hash',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'previous_validator_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'absolute_expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function authenticatable(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeActive(Builder $query): Builder
    {
        $now = now();

        return $query
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->where('absolute_expires_at', '>', $now);
    }

    public function scopeForOwner(Builder $query, Authenticatable $user, string $guard): Builder
    {
        return $query
            ->where('authenticatable_type', $user::class)
            ->where('authenticatable_id', (string) $user->getAuthIdentifier())
            ->where('guard_name', $guard);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        $now = now();

        return $this->expires_at === null
            || $this->absolute_expires_at === null
            || $this->expires_at->lte($now)
            || $this->absolute_expires_at->lte($now);
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }
}
