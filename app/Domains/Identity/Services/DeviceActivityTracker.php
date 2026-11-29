<?php

namespace App\Domains\Identity\Services;

use App\Domains\Identity\Actions\RecordSecurityEvent;
use App\Domains\Identity\Actions\RegisterUserDevice;
use App\Domains\Identity\Models\UserDevice;
use App\Domains\Identity\Notifications\DeviceRegisteredNotification;
use App\Domains\Identity\Support\DeviceCookie;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeviceActivityTracker
{
    /**
     * @deprecated Use DeviceCookie::NAME.
     */
    public const COOKIE_NAME = DeviceCookie::NAME;

    public function __construct(
        private readonly RegisterUserDevice $registerUserDevice,
        private readonly RecordSecurityEvent $recordSecurityEvent,
    ) {
    }

    public function track(Request $request, User $user): UserDevice
    {
        $uuid = $request->cookie(DeviceCookie::NAME);
        $isNewIdentifier = is_string($uuid) === false || Str::isUuid($uuid) === false;

        if ($isNewIdentifier === false) {
            $existingDevice = UserDevice::query()->where('uuid', $uuid)->first();

            if (
                $existingDevice !== null
                && (
                    $existingDevice->user_id !== $user->getKey()
                    || $existingDevice->revoked_at !== null
                )
            ) {
                $isNewIdentifier = true;
            }
        }

        if ($isNewIdentifier) {
            $uuid = (string) Str::uuid();
            Cookie::queue(cookie(
                self::COOKIE_NAME,
                $uuid,
                60 * 24 * 365 * 2,
                '/',
                null,
                config('session.secure') === true || $request->isSecure(),
                true,
                false,
                'lax',
            ));
        }

        $userAgent = (string) $request->userAgent();
        $platform = $this->detectPlatform($userAgent);

        $result = DB::transaction(function () use ($user, $uuid, $platform): array {
            $result = $this->registerUserDevice->handle($user, $uuid, [
                'name' => 'Navigateur web',
                'platform' => $platform,
                'device_type' => 'browser',
            ]);

            if ($result['created']) {
                $this->recordSecurityEvent->handle(
                    'device.registered',
                    'filament',
                    $user,
                    $result['device'],
                    ['source' => 'authenticated_panel'],
                );
            }

            return $result;
        });

        if ($result['created']) {
            DB::afterCommit(
                fn () => $user->notify(new DeviceRegisteredNotification($result['device'])),
            );
        }

        return $result['device'];
    }

    private function detectPlatform(string $userAgent): ?string
    {
        return match (true) {
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'macOS',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };
    }
}
