<?php

use App\Domains\Clients\Data\ClientComparisonAddress;
use App\Domains\Clients\Data\ClientComparisonContact;
use App\Domains\Clients\Data\ClientComparisonContactMethod;
use App\Domains\Clients\Data\ClientComparisonEstablishment;
use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Services\ClientComparisonProfileBuilder;
use App\Domains\Clients\Services\ClientDuplicateDetectionService;
use Illuminate\Support\Facades\DB;

function duplicateDetectionProfile(int $clientId, array $overrides = []): ClientComparisonProfile
{
    $values = array_replace([
        'clientId' => $clientId,
        'clientType' => 'company',
        'reference' => 'CLI-'.$clientId,
        'archived' => false,
        'merged' => false,
        'mergedIntoClientId' => null,
        'legalName' => null,
        'legalNameNormalized' => null,
        'legalNameWithoutLegalForm' => null,
        'tradeName' => null,
        'tradeNameNormalized' => null,
        'legalForm' => null,
        'siren' => null,
        'normalizedSiren' => null,
        'vatNumber' => null,
        'normalizedVatNumber' => null,
        'website' => null,
        'firstName' => null,
        'firstNameNormalized' => null,
        'lastName' => null,
        'lastNameNormalized' => null,
        'establishments' => [],
        'addresses' => [],
        'contacts' => [],
    ], $overrides);

    $values['clientId'] = $clientId;

    return new ClientComparisonProfile(...$values);
}

function duplicateDetectionEstablishment(int $establishmentId, array $overrides = []): ClientComparisonEstablishment
{
    $values = array_replace([
        'establishmentId' => $establishmentId,
        'name' => null,
        'normalizedName' => null,
        'siret' => null,
        'normalizedSiret' => null,
    ], $overrides);

    $values['establishmentId'] = $establishmentId;

    return new ClientComparisonEstablishment(...$values);
}

function duplicateDetectionAddress(int $addressId, array $overrides = []): ClientComparisonAddress
{
    $values = array_replace([
        'addressId' => $addressId,
        'line1' => '',
        'line1Normalized' => '',
        'postalCode' => null,
        'postalCodeNormalized' => null,
        'city' => null,
        'cityNormalized' => null,
        'countryCode' => null,
        'countryCodeNormalized' => null,
        'country' => null,
        'countryNormalized' => null,
        'ownerType' => 'client',
        'ownerId' => 1,
    ], $overrides);

    $values['addressId'] = $addressId;

    return new ClientComparisonAddress(...$values);
}

function duplicateDetectionMethod(
    int $contactMethodId,
    string $channel,
    ?string $value,
    ?string $normalizedValue,
    ?string $type = null,
): ClientComparisonContactMethod {
    return new ClientComparisonContactMethod(
        contactMethodId: $contactMethodId,
        channel: $channel,
        type: $type,
        value: $value ?? '',
        normalizedValue: $normalizedValue,
    );
}

/**
 * @param  list<ClientComparisonContactMethod>  $methods
 */
function duplicateDetectionContact(int $contactId, array $methods = [], array $overrides = []): ClientComparisonContact
{
    $values = array_replace([
        'contactId' => $contactId,
        'firstName' => null,
        'lastName' => null,
        'normalizedFullName' => '',
        'ownerType' => 'client',
        'ownerId' => 1,
        'methods' => $methods,
    ], $overrides);

    $values['contactId'] = $contactId;

    return new ClientComparisonContact(...$values);
}

it('détecte deux sociétés de même type avec des signaux explicables et exclut le type mixte', function (): void {
    $companyOne = duplicateDetectionProfile(1, [
        'legalName' => 'Dupont SARL',
        'legalNameNormalized' => 'dupont sarl',
        'legalNameWithoutLegalForm' => 'dupont',
        'contacts' => [
            duplicateDetectionContact(10, [
                duplicateDetectionMethod(100, 'email', 'shared@example.test', 'shared@example.test'),
            ]),
        ],
    ]);
    $companyTwo = duplicateDetectionProfile(2, [
        'legalName' => 'Dupont SAS',
        'legalNameNormalized' => 'dupont sas',
        'legalNameWithoutLegalForm' => 'dupont',
    ]);
    $individual = duplicateDetectionProfile(3, [
        'clientType' => 'individual',
        'firstName' => 'Élodie',
        'firstNameNormalized' => 'elodie',
        'lastName' => 'Dupont',
        'lastNameNormalized' => 'dupont',
        'contacts' => [
            duplicateDetectionContact(30, [
                duplicateDetectionMethod(300, 'email', 'shared@example.test', 'shared@example.test'),
            ], ['ownerId' => 3]),
        ],
    ]);

    $result = app(ClientDuplicateDetectionService::class)->detect([
        $companyOne,
        $companyTwo,
        $individual,
    ]);

    expect($result->examinedClients)->toBe(3)
        ->and($result->preselectedPairs)->toBe(1)
        ->and($result->pairsWithSignals)->toBe(1)
        ->and($result->pairsWithIncompatibilities)->toBe(0)
        ->and($result->pairs)->toHaveCount(1)
        ->and($result->pairs[0]->firstClientId)->toBe(1)
        ->and($result->pairs[0]->secondClientId)->toBe(2);

    $codes = collect($result->pairs[0]->signals)->pluck('code')->all();

    expect($codes)->toContain('company_name.legal_name_without_legal_form.same')
        ->and($codes)->not->toContain('company_name.legal_name.same');
});

it('déduplique les profils et produit une paire canonique unique', function (): void {
    $profileTen = duplicateDetectionProfile(10, ['tradeNameNormalized' => 'acme']);
    $profileTwo = duplicateDetectionProfile(2, ['tradeNameNormalized' => 'acme']);

    $result = app(ClientDuplicateDetectionService::class)->detect([
        $profileTen,
        $profileTwo,
        $profileTen,
    ]);

    expect($result->examinedClients)->toBe(2)
        ->and($result->preselectedPairs)->toBe(1)
        ->and($result->pairs)->toHaveCount(1)
        ->and($result->pairs[0]->firstClientId)->toBe(2)
        ->and($result->pairs[0]->secondClientId)->toBe(10)
        ->and($result->pairs[0]->firstClientId)->not->toBe($result->pairs[0]->secondClientId);
});

it('ne produit aucune paire sans clé de présélection commune', function (): void {
    $result = app(ClientDuplicateDetectionService::class)->detect([
        duplicateDetectionProfile(1, ['legalNameNormalized' => 'alpha']),
        duplicateDetectionProfile(2, ['legalNameNormalized' => 'beta']),
    ]);

    expect($result->examinedClients)->toBe(2)
        ->and($result->preselectedPairs)->toBe(0)
        ->and($result->pairsWithSignals)->toBe(0)
        ->and($result->pairs)->toBe([]);
});

it('détecte les identifiants légaux identiques et trace leurs établissements', function (): void {
    $first = duplicateDetectionProfile(1, [
        'siren' => '111111111',
        'normalizedSiren' => '111111111',
        'vatNumber' => 'FR11111111111',
        'normalizedVatNumber' => 'FR11111111111',
        'establishments' => [
            duplicateDetectionEstablishment(10, [
                'siret' => '11111111100001',
                'normalizedSiret' => '11111111100001',
            ]),
        ],
    ]);
    $second = duplicateDetectionProfile(2, [
        'siren' => '111111111',
        'normalizedSiren' => '111111111',
        'vatNumber' => 'FR11111111111',
        'normalizedVatNumber' => 'FR11111111111',
        'establishments' => [
            duplicateDetectionEstablishment(20, [
                'siret' => '11111111100001',
                'normalizedSiret' => '11111111100001',
            ]),
        ],
    ]);

    $pair = app(ClientDuplicateDetectionService::class)->detect([$first, $second])->pairs[0];
    $codes = collect($pair->signals)->pluck('code')->all();

    expect($codes)->toContain(
        'legal_identifier.siren.same',
        'legal_identifier.vat_number.same',
        'legal_identifier.siret.same',
    )->and($pair->incompatibilities)->toBe([]);

    $siretSignal = collect($pair->signals)->firstWhere('code', 'legal_identifier.siret.same');

    expect($siretSignal->left->recordType)->toBe('client_establishment')
        ->and($siretSignal->left->recordId)->toBe(10)
        ->and($siretSignal->right->recordId)->toBe(20)
        ->and($siretSignal->values[0]->leftNormalized)->toBe('11111111100001');
});

it('conserve une paire avec SIREN différents et ajoute une incompatibilité de fusion', function (): void {
    $first = duplicateDetectionProfile(1, [
        'legalNameNormalized' => 'dupont',
        'siren' => '111111111',
        'normalizedSiren' => '111111111',
    ]);
    $second = duplicateDetectionProfile(2, [
        'legalNameNormalized' => 'dupont',
        'siren' => '222222222',
        'normalizedSiren' => '222222222',
    ]);

    $result = app(ClientDuplicateDetectionService::class)->detect([$first, $second]);

    expect($result->pairs)->toHaveCount(1)
        ->and($result->pairsWithIncompatibilities)->toBe(1)
        ->and($result->pairs[0]->incompatibilities[0]->code)->toBe('distinct_known_siren')
        ->and(collect($result->pairs[0]->signals)->pluck('code')->all())
        ->not->toContain('legal_identifier.siren.same');
});

it('continue la détection lorsqu’un SIREN est absent', function (): void {
    $pair = app(ClientDuplicateDetectionService::class)->detect([
        duplicateDetectionProfile(1, ['legalNameNormalized' => 'dupont']),
        duplicateDetectionProfile(2, ['legalNameNormalized' => 'dupont']),
    ])->pairs[0];

    expect($pair->incompatibilities)->toBe([])
        ->and(collect($pair->signals)->pluck('code')->all())
        ->toContain('company_name.legal_name.same');
});

it('détecte les noms de société, noms commerciaux et établissements multiples', function (): void {
    $first = duplicateDetectionProfile(1, [
        'legalNameNormalized' => 'dupont sarl',
        'legalNameWithoutLegalForm' => 'dupont',
        'tradeNameNormalized' => 'dupont bt',
        'establishments' => [
            duplicateDetectionEstablishment(10, [
                'name' => 'Agence Ouest',
                'normalizedName' => 'agence ouest',
            ]),
            duplicateDetectionEstablishment(11, [
                'name' => 'Agence Nord',
                'normalizedName' => 'agence nord',
            ]),
        ],
    ]);
    $second = duplicateDetectionProfile(2, [
        'legalNameNormalized' => 'dupont sas',
        'legalNameWithoutLegalForm' => 'dupont',
        'tradeNameNormalized' => 'dupont bt',
        'establishments' => [
            duplicateDetectionEstablishment(20, [
                'name' => 'Agence Ouest',
                'normalizedName' => 'agence ouest',
            ]),
        ],
    ]);

    $pair = app(ClientDuplicateDetectionService::class)->detect([$first, $second])->pairs[0];
    $codes = collect($pair->signals)->pluck('code')->all();

    expect($codes)->toContain(
        'company_name.legal_name_without_legal_form.same',
        'trade_name.same',
        'establishment.name.same',
    )->and($codes)->not->toContain('company_name.legal_name.same');
});

it('détecte l’identité complète des particuliers avec casse et accents', function (): void {
    $first = duplicateDetectionProfile(1, [
        'clientType' => 'individual',
        'firstName' => 'Élodie',
        'firstNameNormalized' => 'elodie',
        'lastName' => 'Dupont',
        'lastNameNormalized' => 'dupont',
    ]);
    $second = duplicateDetectionProfile(2, [
        'clientType' => 'individual',
        'firstName' => 'ELODIE',
        'firstNameNormalized' => 'elodie',
        'lastName' => 'DUPONT',
        'lastNameNormalized' => 'dupont',
    ]);

    $pair = app(ClientDuplicateDetectionService::class)->detect([$first, $second])->pairs[0];
    $codes = collect($pair->signals)->pluck('code')->all();

    expect($codes)->toContain(
        'person_identity.first_name.same',
        'person_identity.last_name.same',
        'person_identity.full_name.same',
    );
});

it('ne détecte pas deux identités de particuliers différentes', function (): void {
    $result = app(ClientDuplicateDetectionService::class)->detect([
        duplicateDetectionProfile(1, [
            'clientType' => 'individual',
            'firstNameNormalized' => 'elodie',
            'lastNameNormalized' => 'martin',
        ]),
        duplicateDetectionProfile(2, [
            'clientType' => 'individual',
            'firstNameNormalized' => 'jean',
            'lastNameNormalized' => 'dupont',
        ]),
    ]);

    expect($result->preselectedPairs)->toBe(0)
        ->and($result->pairs)->toBe([]);
});

it('détecte les adresses et coordonnées multiples avec traçabilité', function (): void {
    $first = duplicateDetectionProfile(1, [
        'legalNameNormalized' => 'dupont',
        'addresses' => [
            duplicateDetectionAddress(10, [
                'line1' => ' 12 Rue de l’Église ',
                'line1Normalized' => '12 rue de l eglise',
                'postalCode' => '75001',
                'postalCodeNormalized' => '75001',
                'city' => 'Paris',
                'cityNormalized' => 'paris',
                'country' => 'France',
                'countryNormalized' => 'france',
                'ownerType' => 'client',
                'ownerId' => 1,
            ]),
            duplicateDetectionAddress(11, [
                'line1' => '2 rue de Lyon',
                'line1Normalized' => '2 rue de lyon',
                'postalCode' => '69001',
                'postalCodeNormalized' => '69001',
                'city' => 'Lyon',
                'cityNormalized' => 'lyon',
                'country' => 'France',
                'countryNormalized' => 'france',
                'ownerType' => 'establishment',
                'ownerId' => 10,
            ]),
        ],
        'contacts' => [
            duplicateDetectionContact(10, [
                duplicateDetectionMethod(100, 'email', ' Contact@C2ME.FR ', 'contact@c2me.fr', 'professional'),
                duplicateDetectionMethod(101, 'phone', '02 51 00 12 34', '+33251001234', 'mobile'),
            ]),
            duplicateDetectionContact(11, [
                duplicateDetectionMethod(110, 'email', 'second@c2me.fr', 'second@c2me.fr'),
            ], ['ownerType' => 'establishment', 'ownerId' => 10]),
        ],
    ]);
    $second = duplicateDetectionProfile(2, [
        'legalNameNormalized' => 'dupont',
        'addresses' => [
            duplicateDetectionAddress(20, [
                'line1' => '12 rue de l’église',
                'line1Normalized' => '12 rue de l eglise',
                'postalCode' => '75001',
                'postalCodeNormalized' => '75001',
                'city' => 'PARIS',
                'cityNormalized' => 'paris',
                'country' => 'FRANCE',
                'countryNormalized' => 'france',
                'ownerType' => 'client',
                'ownerId' => 2,
            ]),
            duplicateDetectionAddress(21, [
                'line1' => '3 rue de Lyon',
                'line1Normalized' => '3 rue de lyon',
                'postalCode' => '69001',
                'postalCodeNormalized' => '69001',
                'city' => 'Lyon',
                'cityNormalized' => 'lyon',
                'country' => 'France',
                'countryNormalized' => 'france',
                'ownerType' => 'establishment',
                'ownerId' => 20,
            ]),
        ],
        'contacts' => [
            duplicateDetectionContact(20, [
                duplicateDetectionMethod(200, 'email', 'contact@c2me.fr', 'contact@c2me.fr', 'professional'),
                duplicateDetectionMethod(201, 'phone', '+33 2 51 00 12 34', '+33251001234', 'mobile'),
            ]),
            duplicateDetectionContact(21, [
                duplicateDetectionMethod(210, 'email', 'second@c2me.fr', 'second@c2me.fr'),
            ], ['ownerType' => 'establishment', 'ownerId' => 20]),
        ],
    ]);

    $pair = app(ClientDuplicateDetectionService::class)->detect([$first, $second])->pairs[0];
    $codes = collect($pair->signals)->pluck('code')->all();

    expect($codes)->toContain(
        'address.full.same',
        'address.locality.same',
        'email.same',
        'phone.same',
    );

    $emailSignal = collect($pair->signals)->firstWhere('code', 'email.same');

    expect($emailSignal->left->clientId)->toBe(1)
        ->and($emailSignal->left->recordType)->toBe('client_contact_method')
        ->and($emailSignal->left->recordId)->toBe(100)
        ->and($emailSignal->left->ownerType)->toBe('client_contact')
        ->and($emailSignal->left->ownerId)->toBe(10)
        ->and($emailSignal->values[0]->leftOriginal)->toBe(' Contact@C2ME.FR ')
        ->and($emailSignal->values[0]->leftNormalized)->toBe('contact@c2me.fr');

    $fullAddressSignal = collect($pair->signals)->firstWhere('code', 'address.full.same');

    expect($fullAddressSignal->left->recordType)->toBe('client_address')
        ->and($fullAddressSignal->left->recordId)->toBe(10)
        ->and($fullAddressSignal->left->ownerType)->toBe('client')
        ->and($fullAddressSignal->left->ownerId)->toBe(1)
        ->and($fullAddressSignal->values)->toHaveCount(4);
});

it('normalise le site internet pour la comparaison', function (): void {
    $sameWebsitePair = app(ClientDuplicateDetectionService::class)->detect([
        duplicateDetectionProfile(1, [
            'legalNameNormalized' => 'dupont',
            'website' => 'https://www.Example.com/',
        ]),
        duplicateDetectionProfile(2, [
            'legalNameNormalized' => 'dupont',
            'website' => 'http://example.com',
        ]),
    ])->pairs[0];

    expect(collect($sameWebsitePair->signals)->pluck('code')->all())->toContain('website.same');

    $subdomainPair = app(ClientDuplicateDetectionService::class)->detect([
        duplicateDetectionProfile(3, [
            'legalNameNormalized' => 'dupont',
            'website' => 'https://blog.example.com',
        ]),
        duplicateDetectionProfile(4, [
            'legalNameNormalized' => 'dupont',
            'website' => 'https://example.com',
        ]),
    ])->pairs[0];

    expect(collect($subdomainPair->signals)->pluck('code')->all())->not->toContain('website.same');
});

it('exclut les clients archivés en mode standard et les inclut en mode archives', function (): void {
    $activeClient = Client::factory()->create(['type' => 'company']);
    $activeClient->companyDetails()->create(['legal_name' => 'Client Actif']);
    $archivedClient = Client::factory()->create(['type' => 'company']);
    $archivedClient->companyDetails()->create(['legal_name' => 'Client Archivé']);

    ClientAddress::factory()->create([
        'client_id' => $activeClient->id,
        'line_1' => '1 rue Commune',
        'postal_code' => '75001',
        'city' => 'Paris',
        'country_code' => 'FR',
        'country' => 'France',
    ]);
    $archivedAddress = ClientAddress::factory()->create([
        'client_id' => $archivedClient->id,
        'line_1' => '1 rue Commune',
        'postal_code' => '75001',
        'city' => 'Paris',
        'country_code' => 'FR',
        'country' => 'France',
    ]);
    $archivedAddress->archive();
    $archivedClient->archive();

    $builder = app(ClientComparisonProfileBuilder::class);
    $service = app(ClientDuplicateDetectionService::class);

    $archivedProfile = $builder->build($archivedClient, ClientComparisonMode::Archives);

    $standardResult = $service->detect([
        $builder->build($activeClient),
        $archivedProfile,
    ]);

    expect($standardResult->examinedClients)->toBe(1)
        ->and($standardResult->pairs)->toBe([]);

    $archivesResult = $service->detect([
        $builder->build($activeClient, ClientComparisonMode::Archives),
        $archivedProfile,
    ], ClientComparisonMode::Archives);

    expect($archivesResult->examinedClients)->toBe(2)
        ->and($archivesResult->pairs)->toHaveCount(1)
        ->and(collect($archivesResult->pairs[0]->signals)->pluck('code')->all())
        ->toContain('address.full.same')
        ->and(DB::table('client_duplicate_candidates')->count())->toBe(0);
});

it('exclut un profil fusionné fourni au moteur', function (): void {
    $result = app(ClientDuplicateDetectionService::class)->detect([
        duplicateDetectionProfile(1, [
            'legalNameNormalized' => 'dupont',
            'merged' => true,
            'mergedIntoClientId' => 2,
        ]),
        duplicateDetectionProfile(2, ['legalNameNormalized' => 'dupont']),
    ]);

    expect($result->examinedClients)->toBe(1)
        ->and($result->pairs)->toBe([]);
});
