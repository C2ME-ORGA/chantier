<?php

namespace App\Filament\Auth;

use App\Domains\Identity\Actions\RecordSecurityEvent;
use App\Domains\Identity\Catalog\SecurityEventChannel;
use App\Domains\Identity\Services\DeviceActivityTracker;
use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Validation\ValidationException;

final class TrackedLogin extends Login
{
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $isMultiFactorChallenge = filled($this->userUndertakingMultiFactorAuthentication);
        $challengeUser = $isMultiFactorChallenge
            ? $this->getUserUndertakingMultiFactorAuthentication()
            : null;

        try {
            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            app(RecordSecurityEvent::class)->handle(
                $isMultiFactorChallenge ? 'mfa.challenge.failed' : 'login.failed',
                SecurityEventChannel::FILAMENT,
                $challengeUser instanceof User ? $challengeUser : null,
                context: [
                    'method' => $isMultiFactorChallenge ? 'totp' : 'password',
                    'failure_code' => $isMultiFactorChallenge ? 'invalid_mfa_challenge' : 'invalid_credentials',
                    'source' => 'filament_login',
                ],
            );

            throw $exception;
        }

        $authenticatedUser = Filament::auth()->user();

        if ($response !== null && $authenticatedUser instanceof User) {
            // The login is complete (including MFA when enabled): register or
            // resolve the current device before writing the successful events.
            $device = app(DeviceActivityTracker::class)->track(request(), $authenticatedUser);

            if ($isMultiFactorChallenge) {
                app(RecordSecurityEvent::class)->handle(
                    'mfa.challenge.succeeded',
                    SecurityEventChannel::FILAMENT,
                    $authenticatedUser,
                    $device,
                    context: [
                        'method' => 'totp',
                        'source' => 'filament_login',
                    ],
                );
            }

            app(RecordSecurityEvent::class)->handle(
                'login.succeeded',
                SecurityEventChannel::FILAMENT,
                $authenticatedUser,
                $device,
                context: ['source' => 'filament_login'],
            );
        }

        return $response;
    }
}
