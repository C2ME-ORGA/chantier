<?php

use App\Domains\Documents\Data\DocumentExpirationState;
use App\Domains\Documents\Services\DocumentExpirationService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-16 15:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('classe les échéances selon la fenêtre de 30 jours calendaires', function (?string $expiresAt, DocumentExpirationState $expected): void {
    $service = app(DocumentExpirationService::class);
    $date = $service->parseDate($expiresAt);

    expect($service->stateFor($date))->toBe($expected);
})->with([
    'sans échéance' => [null, DocumentExpirationState::None],
    'hier' => ['2026-12-15', DocumentExpirationState::Expired],
    'aujourd’hui' => ['2026-12-16', DocumentExpirationState::DueSoon],
    'J+1' => ['2026-12-17', DocumentExpirationState::DueSoon],
    'J+30' => ['2027-01-15', DocumentExpirationState::DueSoon],
    'J+31' => ['2027-01-16', DocumentExpirationState::Valid],
]);

it('normalise les dates facultatives et rejette les formats invalides', function (): void {
    $service = app(DocumentExpirationService::class);

    expect($service->parseDate(null))->toBeNull()
        ->and($service->parseDate('   '))->toBeNull()
        ->and($service->parseDate('2026-12-31')?->toDateString())->toBe('2026-12-31')
        ->and($service->parseDate(new DateTimeImmutable('2027-01-01 00:30:00+02:00'))?->toDateString())->toBe('2026-12-31');

    foreach (['31/12/2026', '2026-02-30', 'tomorrow', 123] as $invalid) {
        expect(fn () => $service->parseDate($invalid))->toThrow(ValidationException::class);
    }

    try {
        $service->parseDate('2026-02-30');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('expires_at');
    }
});

it('expose la date limite J+30 calculée depuis la date de référence', function (): void {
    $service = app(DocumentExpirationService::class);
    $today = $service->today();

    expect($today)->toBeInstanceOf(CarbonImmutable::class)
        ->and($today->toDateString())->toBe('2026-12-16')
        ->and($service->dueSoonLimit($today)->toDateString())->toBe('2027-01-15');
});
