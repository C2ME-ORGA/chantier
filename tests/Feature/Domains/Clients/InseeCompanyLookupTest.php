<?php

use App\Domains\Clients\Data\InseeCompanyLookupReason;
use App\Domains\Clients\Data\InseeCompanyLookupStatus;
use App\Domains\Clients\Data\InseeCompanySuggestion;
use App\Domains\Clients\Services\InseeCompanyLookup;
use App\Domains\Clients\Services\InseeSireneVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

beforeEach(function (): void {
    config([
        'services.insee.sirene_base_url' => 'https://api.insee.fr/api-sirene/3.11',
        'services.insee.sirene_api_key' => 'test-api-key',
        'services.insee.connect_timeout' => 1,
        'services.insee.timeout' => 2,
    ]);
});

function inseeCompanyLookupLegalUnitPayload(array $overrides = []): array
{
    return array_merge([
        'siren' => '732829320',
        'denominationUniteLegale' => 'SARL C2ME',
        'denominationUsuelle1UniteLegale' => 'C2ME',
        'categorieJuridiqueUniteLegale' => '5499',
        'activitePrincipaleUniteLegale' => '43.91B',
        'etatAdministratifUniteLegale' => 'A',
        'dateCreationUniteLegale' => '2023-03-01',
    ], $overrides);
}

it('returns a mapped suggestion when a valid SIREN is found', function (): void {
    Http::fake([
        'api.insee.fr/api-sirene/3.11/siren/732829320' => Http::response([
            'header' => ['statut' => 200],
            'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732 829 320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->isFound())->toBeTrue()
        ->and($result->hasSuggestion())->toBeTrue()
        ->and($result->identifier)->toBe('732829320')
        ->and($result->reason)->toBeNull()
        ->and($result->suggestion)->toBeInstanceOf(InseeCompanySuggestion::class)
        ->and($result->suggestion?->toArray())->toBe([
            'legal_name' => 'SARL C2ME',
            'trade_name' => 'C2ME',
            'siren' => '732829320',
            'siret' => null,
            'ape_code' => '43.91B',
            'legal_form_code' => '5499',
            'legal_unit_administrative_status' => 'A',
            'establishment_administrative_status' => null,
            'incorporation_date' => '2023-03-01',
            'address' => null,
            'is_head_office' => null,
            'source' => 'INSEE',
        ])
        ->and($result->explanation())->not->toContain('test-api-key');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.insee.fr/api-sirene/3.11/siren/732829320'
        && $request->hasHeader('X-INSEE-Api-Key-Integration', 'test-api-key')
    );
});

it('returns a mapped suggestion when a valid SIRET is found', function (): void {
    Http::fake([
        'api.insee.fr/api-sirene/3.11/siret/73282932000074' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'siret' => '73282932000074',
                'siren' => '732829320',
                'etatAdministratifEtablissement' => 'F',
                'activitePrincipaleEtablissement' => '43.91C',
                'denominationUsuelleEtablissement' => 'C2ME Montaigu',
                'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                'adresseEtablissement' => [
                    'numeroVoieEtablissement' => '12',
                    'typeVoieEtablissement' => 'RUE',
                    'libelleVoieEtablissement' => 'DE LA GARE',
                    'codePostalEtablissement' => '85600',
                    'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('732 829 320 00074', '732 829 320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->hasSuggestion())->toBeTrue()
        ->and($result->identifier)->toBe('73282932000074')
        ->and($result->reason)->toBeNull()
        ->and($result->suggestion?->siret)->toBe('73282932000074')
        ->and($result->suggestion?->siren)->toBe('732829320')
        ->and($result->suggestion?->tradeName)->toBe('C2ME Montaigu')
        ->and($result->suggestion?->apeCode)->toBe('43.91C')
        ->and($result->suggestion?->legalUnitAdministrativeStatus)->toBe('A')
        ->and($result->suggestion?->establishmentAdministrativeStatus)->toBe('F')
        ->and($result->suggestion?->address)->toBe([
            'line_1' => '12 RUE DE LA GARE',
            'line_2' => null,
            'line_3' => null,
            'postal_code' => '85600',
            'city' => 'MONTAIGU-VENDEE',
            'country_code' => 'FR',
            'country' => 'France',
        ]);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.insee.fr/api-sirene/3.11/siret/73282932000074'
        && $request->hasHeader('X-INSEE-Api-Key-Integration', 'test-api-key')
    );
});

it('returns a partial SIREN suggestion when at least one useful field exists', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'uniteLegale' => [
                'siren' => '732829320',
                'denominationUniteLegale' => 'SARL C2ME',
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->hasSuggestion())->toBeTrue()
        ->and($result->suggestion?->legalName)->toBe('SARL C2ME')
        ->and($result->suggestion?->tradeName)->toBeNull()
        ->and($result->suggestion?->apeCode)->toBeNull()
        ->and($result->suggestion?->address)->toBeNull();
});

it('returns a partial SIRET suggestion when establishment data exists with an incomplete legal unit', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'siret' => '73282932000074',
                'siren' => '732829320',
                'denominationUsuelleEtablissement' => 'C2ME Montaigu',
                'etatAdministratifEtablissement' => 'F',
                'uniteLegale' => [
                    'siren' => '732829320',
                ],
                'adresseEtablissement' => [
                    'codePostalEtablissement' => '85600',
                    'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->hasSuggestion())->toBeTrue()
        ->and($result->suggestion?->legalName)->toBeNull()
        ->and($result->suggestion?->tradeName)->toBe('C2ME Montaigu')
        ->and($result->suggestion?->legalUnitAdministrativeStatus)->toBeNull()
        ->and($result->suggestion?->establishmentAdministrativeStatus)->toBe('F')
        ->and($result->suggestion?->address['postal_code'])->toBe('85600');
});

it('rejects a malformed SIREN locally without calling the API', function (): void {
    Http::fake();

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('  73282932A  ');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Invalid)
        ->and($result->isInvalid())->toBeTrue()
        ->and($result->hasSuggestion())->toBeFalse()
        ->and($result->suggestion)->toBeNull()
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InvalidIdentifier)
        ->and($result->identifier)->toBe('73282932A');

    Http::assertNothingSent();
});

it('rejects a SIREN with an invalid checksum locally without calling the API', function (): void {
    Http::fake();

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829321');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Invalid)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InvalidIdentifier);

    Http::assertNothingSent();
});

it('rejects an invalid SIRET locally without calling the API', function (): void {
    Http::fake();

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000075');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Invalid)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InvalidIdentifier);

    Http::assertNothingSent();
});

it('rejects a SIRET incoherent with a supplied SIREN locally without calling the API', function (): void {
    Http::fake();

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074', '123456782');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Invalid)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InvalidIdentifier);

    Http::assertNothingSent();
});

it('returns not found when INSEE reports a missing SIREN', function (): void {
    Http::fake(['*' => Http::response(['header' => ['statut' => 404]], 404)]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732 829 320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::NotFound)
        ->and($result->isNotFound())->toBeTrue()
        ->and($result->hasSuggestion())->toBeFalse()
        ->and($result->suggestion)->toBeNull()
        ->and($result->reason)->toBeNull()
        ->and($result->identifier)->toBe('732829320')
        ->and($result->explanation())->toContain('Aucune entreprise');
});

it('returns not found when INSEE reports a missing SIRET', function (): void {
    Http::fake(['*' => Http::response(['header' => ['statut' => 404]], 404)]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::NotFound)
        ->and($result->hasSuggestion())->toBeFalse()
        ->and($result->identifier)->toBe('73282932000074');
});

it('returns unavailable with a not configured reason when the API key is missing', function (): void {
    config(['services.insee.sirene_api_key' => null]);
    Http::fake();

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->isUnavailable())->toBeTrue()
        ->and($result->hasSuggestion())->toBeFalse()
        ->and($result->reason)->toBe(InseeCompanyLookupReason::NotConfigured);

    Http::assertNothingSent();
});

it('maps an INSEE HTTP error to an unavailable result without exposing technical details', function (): void {
    Http::fake(['*' => Http::response([], 503)]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::HttpError)
        ->and($result->suggestion)->toBeNull()
        ->and($result->explanation())->not->toContain('503')
        ->and($result->explanation())->not->toContain('http_')
        ->and($result->explanation())->not->toContain('test-api-key');
});

it('maps an unexpected INSEE response shape to an unavailable result', function (): void {
    Http::fake(['*' => Http::response(['header' => ['statut' => 200]])]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::UnexpectedResponse);
});

it('maps a network failure to a connection error reason', function (): void {
    Http::fake(function (): never {
        throw new ConnectionException('Connexion impossible');
    });

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::ConnectionError)
        ->and($result->explanation())->not->toContain('Connexion impossible');
});

it('maps an unexpected exception to an unexpected error reason', function (): void {
    Http::fake(function (): never {
        throw new RuntimeException('Erreur interne sensible');
    });

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::UnexpectedError)
        ->and($result->explanation())->not->toContain('Erreur interne sensible');
});

it('rejects a SIREN response whose identifier differs from the requested one', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'uniteLegale' => inseeCompanyLookupLegalUnitPayload(['siren' => '123456782']),
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InconsistentIdentifiers)
        ->and($result->suggestion)->toBeNull();
});

it('returns insufficient data when a SIREN response has no useful business data', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'uniteLegale' => ['siren' => '732829320'],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InsufficientData)
        ->and($result->suggestion)->toBeNull();
});

it('returns insufficient data when a SIREN response is empty', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'uniteLegale' => [],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InsufficientData)
        ->and($result->suggestion)->toBeNull();
});

it('never treats a legal unit only payload as a confirmed establishment', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InsufficientData)
        ->and($result->suggestion)->toBeNull();
});

it('rejects a SIRET response whose establishment identifier differs from the requested one', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'siret' => '73282932000082',
                'siren' => '732829320',
                'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                'adresseEtablissement' => [
                    'codePostalEtablissement' => '85600',
                    'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InconsistentIdentifiers)
        ->and($result->suggestion)->toBeNull();
});

it('rejects incoherent identifiers returned by INSEE for a SIRET', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'siret' => '73282932000074',
                'siren' => '123456782',
                'uniteLegale' => inseeCompanyLookupLegalUnitPayload(['siren' => '123456782']),
                'adresseEtablissement' => [
                    'codePostalEtablissement' => '85600',
                    'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InconsistentIdentifiers)
        ->and($result->suggestion)->toBeNull();
});

it('returns a partial suggestion when the establishment identifier is coherent and one useful field exists', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'siret' => '73282932000074',
                'siren' => '732829320',
                'uniteLegale' => [],
                'adresseEtablissement' => [
                    'codePostalEtablissement' => '85600',
                    'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->hasSuggestion())->toBeTrue()
        ->and($result->suggestion?->siret)->toBe('73282932000074')
        ->and($result->suggestion?->siren)->toBe('732829320')
        ->and($result->suggestion?->address)->toBe([
            'line_1' => null,
            'line_2' => null,
            'line_3' => null,
            'postal_code' => '85600',
            'city' => 'MONTAIGU-VENDEE',
            'country_code' => 'FR',
            'country' => 'France',
        ]);
});

it('rejects a SIRET response whose returned identifier is invalid', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'siret' => '73282932000075',
                'siren' => '732829320',
                'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InconsistentIdentifiers)
        ->and($result->suggestion)->toBeNull();
});

it('returns insufficient data when a coherent SIRET response has no useful business data', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200],
            'etablissement' => [
                'siret' => '73282932000074',
                'siren' => '732829320',
                'uniteLegale' => [],
                'adresseEtablissement' => [],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchBySiret('73282932000074');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InsufficientData)
        ->and($result->suggestion)->toBeNull();
});

it('maps coherent establishments for a SIREN and reports truncation', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200, 'total' => 150],
            'etablissements' => [
                [
                    'siret' => '73282932000074',
                    'siren' => '732829320',
                    'etablissementSiege' => true,
                    'etatAdministratifEtablissement' => 'A',
                    'activitePrincipaleEtablissement' => '43.91C',
                    'denominationUsuelleEtablissement' => 'C2ME Montaigu',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                    'adresseEtablissement' => [
                        'numeroVoieEtablissement' => '12',
                        'typeVoieEtablissement' => 'RUE',
                        'libelleVoieEtablissement' => 'DE LA GARE',
                        'codePostalEtablissement' => '85600',
                        'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
                    ],
                ],
                [
                    'siret' => '73282932000082',
                    'siren' => '732829320',
                    'etablissementSiege' => false,
                    'etatAdministratifEtablissement' => 'F',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
                [
                    'siret' => '35600000000048',
                    'siren' => '356000000',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(['siren' => '356000000']),
                ],
                [
                    'siret' => '73282932000082',
                    'siren' => '123456782',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(['siren' => '123456782']),
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732 829 320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->isFound())->toBeTrue()
        ->and($result->identifier)->toBe('732829320')
        ->and($result->establishments)->toHaveCount(2)
        ->and($result->hasEstablishments())->toBeTrue()
        ->and($result->total)->toBe(150)
        ->and($result->truncated)->toBeTrue()
        ->and($result->reason)->toBeNull();

    expect($result->establishments[0]->siret)->toBe('73282932000074')
        ->and($result->establishments[0]->name)->toBe('C2ME Montaigu')
        ->and($result->establishments[0]->apeCode)->toBe('43.91C')
        ->and($result->establishments[0]->administrativeStatus)->toBe('A')
        ->and($result->establishments[0]->isHeadOffice)->toBeTrue()
        ->and($result->establishments[0]->address)->toBe([
            'line_1' => '12 RUE DE LA GARE',
            'line_2' => null,
            'line_3' => null,
            'postal_code' => '85600',
            'city' => 'MONTAIGU-VENDEE',
            'country_code' => 'FR',
            'country' => 'France',
        ]);

    expect($result->establishments[1]->siret)->toBe('73282932000082')
        ->and($result->establishments[1]->administrativeStatus)->toBe('F')
        ->and($result->establishments[1]->isHeadOffice)->toBeFalse()
        ->and($result->establishments[1]->address)->toBeNull();
});

it('returns not found when INSEE reports no establishment for a SIREN', function (): void {
    Http::fake(['*' => Http::response(['header' => ['statut' => 404]], 404)]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::NotFound)
        ->and($result->isNotFound())->toBeTrue()
        ->and($result->establishments)->toBe([])
        ->and($result->reason)->toBeNull();
});

it('returns an empty found establishment result when INSEE returns an empty list', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200, 'total' => 0],
            'etablissements' => [],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->establishments)->toBe([])
        ->and($result->hasEstablishments())->toBeFalse()
        ->and($result->total)->toBe(0)
        ->and($result->truncated)->toBeFalse();
});

it('rejects an invalid SIREN for establishment search without calling the API', function (): void {
    Http::fake();

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732829321');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Invalid)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::InvalidIdentifier)
        ->and($result->establishments)->toBe([]);

    Http::assertNothingSent();
});

it('maps an unavailable establishment search to a controlled reason', function (): void {
    Http::fake(['*' => Http::response([], 503)]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Unavailable)
        ->and($result->reason)->toBe(InseeCompanyLookupReason::HttpError)
        ->and($result->establishments)->toBe([]);
});

it('reports truncation when INSEE total exceeds the number of received records', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200, 'total' => 5, 'debut' => 0, 'nombre' => 2],
            'etablissements' => [
                [
                    'siret' => '73282932000074',
                    'siren' => '732829320',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
                [
                    'siret' => '73282932000082',
                    'siren' => '732829320',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->establishments)->toHaveCount(2)
        ->and($result->total)->toBe(5)
        ->and($result->truncated)->toBeTrue();
});

it('does not report truncation when received records are only filtered by the mapping', function (): void {
    Http::fake([
        '*' => Http::response([
            'header' => ['statut' => 200, 'total' => 4, 'debut' => 0, 'nombre' => 4],
            'etablissements' => [
                [
                    'siret' => '73282932000074',
                    'siren' => '732829320',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
                [
                    'siret' => '73282932000082',
                    'siren' => '732829320',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
                [
                    'siret' => '35600000000048',
                    'siren' => '356000000',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(['siren' => '356000000']),
                ],
                [
                    'siret' => '73282932000074',
                    'siren' => '732829320',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->establishments)->toHaveCount(2)
        ->and($result->total)->toBe(4)
        ->and($result->truncated)->toBeFalse();
});

it('does not report truncation when INSEE pagination total is unavailable', function (mixed $total): void {
    $header = ['statut' => 200];

    if ($total !== null) {
        $header['total'] = $total;
    }

    Http::fake([
        '*' => Http::response([
            'header' => $header,
            'etablissements' => [
                [
                    'siret' => '73282932000074',
                    'siren' => '732829320',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
                [
                    'siret' => '73282932000082',
                    'siren' => '732829320',
                    'uniteLegale' => inseeCompanyLookupLegalUnitPayload(),
                ],
            ],
        ]),
    ]);

    $result = (new InseeCompanyLookup(new InseeSireneVerifier))
        ->searchEstablishmentsBySiren('732829320');

    expect($result->status)->toBe(InseeCompanyLookupStatus::Found)
        ->and($result->establishments)->toHaveCount(2)
        ->and($result->total)->toBe(2)
        ->and($result->truncated)->toBeFalse();
})->with([
    'total absent' => [null],
    'total non entier' => ['inconnu'],
]);
