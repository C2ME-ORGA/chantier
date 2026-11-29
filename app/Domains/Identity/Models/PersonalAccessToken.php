<?php

namespace App\Domains\Identity\Models;

use App\Domains\Identity\Support\DeviceCookie;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * @property int|null $device_id
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    protected static function booted(): void
    {
        static::creating(function (self $token): void {
            if ($token->tokenable_type !== User::class) {
                return;
            }

            $deviceQuery = UserDevice::query()
                ->where('user_id', $token->tokenable_id)
                ->whereNull('revoked_at');

            if ($token->device_id !== null) {
                $deviceQuery->whereKey($token->device_id);
            } else {
                $uuid = request()->cookie(DeviceCookie::NAME);

                if (! is_string($uuid) || ! Str::isUuid($uuid)) {
                    throw new AuthorizationException(
                        'Un appareil actif doit être associé à tout nouveau token API.',
                    );
                }

                $deviceQuery->where('uuid', $uuid);
            }

            $device = $deviceQuery->first();

            if ($device === null) {
                throw new AuthorizationException(
                    'Impossible de créer un token pour un appareil absent ou révoqué.',
                );
            }

            $token->device_id = $device->getKey();
        });
    }

    /**
     * Get the device that owns this API token.
     *
     * @return BelongsTo<UserDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(UserDevice::class);
    }
}
