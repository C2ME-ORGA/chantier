<?php

use App\Domains\Clients\Data\InseeVerificationStatus;
use App\Domains\Clients\Services\InseeSireneVerifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config([
        'services.insee.sirene_base_url' => 'https://api.insee.fr/api-sirene/3.11',
        'services.insee.sirene_api_key' => 'test-api-key',
        'services.insee.connect_timeout' => 1,
        'services.insee.timeout' => 2,
    ]);
});

it('verifies a normalized and locally valid SIREN through the official Sirene API', function (): void {
    Http::fake([
        'api.insee.fr/api-sirene/3.11/siren/732829320' => Http::response([
            'header' => ['statut' => 200],
            'uniteLegale' => ['siren' => '732829320', 'denominationUniteLegale' => 'C2ME'],
        ]),
    ]);

    $result = (new InseeSireneVerifier)->verifySiren('732 829 320');

    expect($result->status)->toBe(InseeVerificationStatus::VERIFIED)
        ->and($result->identifier)->toBe('732829320')
        ->and($result->data)->toMatchArray(['siren' => '732829320']);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.insee.fr/api-sirene/3.11/siren/732829320'
        && $request->hasHeader('X-INSEE-Api-Key-Integration', 'test-api-key')
    );
});

it('verifies a locally valid SIRET through the official Sirene API', function (): void {
    Http::fake([
        'api.insee.fr/api-sirene/3.11/siret/73282932000074' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => ['siret' => '73282932000074'],
        ]),
    ]);

    $result = (new InseeSireneVerifier)->verifySiret('732 829 320 00074', '732 829 320');

    expect($result->status)->toBe(InseeVerificationStatus::VERIFIED)
        ->and($result->identifier)->toBe('73282932000074')
        ->and($result->data)->toMatchArray(['siret' => '73282932000074']);
});

it('rejects an invalid SIREN locally without calling INSEE', function (): void {
    Http::fake();

    expect(fn () => (new InseeSireneVerifier)->verifySiren('732829321'))
        ->toThrow(ValidationException::class);

    Http::assertNothingSent();
});

it('rejects an invalid supplied SIREN before verifying a SIRET', function (): void {
    Http::fake();

    expect(fn () => (new InseeSireneVerifier)->verifySiret('73282932000074', '123456789'))
        ->toThrow(ValidationException::class);

    Http::assertNothingSent();
});

it('rejects an incoherent SIRET locally without calling INSEE', function (): void {
    Http::fake();

    expect(fn () => (new InseeSireneVerifier)->verifySiret('73282932000074', '123456782'))
        ->toThrow(ValidationException::class);

    Http::assertNothingSent();
});

it('distinguishes an identifier not found by INSEE', function (): void {
    Http::fake(['*' => Http::response(['header' => ['statut' => 404]], 404)]);

    $result = (new InseeSireneVerifier)->verifySiren('732829320');

    expect($result->status)->toBe(InseeVerificationStatus::NOT_FOUND);
});

it('returns unavailable instead of blocking when the API returns a server error', function (): void {
    Http::fake(['*' => Http::response([], 503)]);

    $result = (new InseeSireneVerifier)->verifySiren('732829320');

    expect($result->status)->toBe(InseeVerificationStatus::UNAVAILABLE)
        ->and($result->reason)->toBe('http_503');
});

it('returns unavailable when the API key is not configured', function (): void {
    config(['services.insee.sirene_api_key' => null]);

    $result = (new InseeSireneVerifier)->verifySiren('732829320');

    expect($result->status)->toBe(InseeVerificationStatus::UNAVAILABLE)
        ->and($result->reason)->toBe('not_configured');

    Http::assertNothingSent();
});

it('returns unavailable when the API response does not contain the expected resource', function (): void {
    Http::fake(['*' => Http::response(['header' => ['statut' => 200]])]);

    $result = (new InseeSireneVerifier)->verifySiren('732829320');

    expect($result->status)->toBe(InseeVerificationStatus::UNAVAILABLE)
        ->and($result->reason)->toBe('unexpected_response');
});
