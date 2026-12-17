<?php

use App\\Domains\\Clients\\Data\\InseeCompanySuggestion;

it('maps legal unit identity and administrative fields from Sirene', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'siren' => '732829320',
        'denominationUniteLegale' => 'SARL C2ME',
        'denominationUsuelle1UniteLegale' => 'C2ME',
        'categorieJuridiqueUniteLegale' => '5499',
        'activitePrincipaleUniteLegale' => '43.91B',
        'etatAdministratifUniteLegale' => 'A',
        'dateCreationUniteLegale' => '2023-03-01',
    ]);

    expect($suggestion->toArray())->toMatchArray([
        'legal_name' => 'SARL C2ME',
        'trade_name' => 'C2ME',
        'siren' => '732829320',
        'siret' => null,
        'ape_code' => '43.91B',
        'legal_form' => '5499',
        'administrative_status' => 'A',
        'incorporation_date' => '2023-03-01',
        'source' => 'INSEE',
    ]);
});

it('maps establishment identity and formats its address using available fields', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'etatAdministratifEtablissement' => 'A',
        'activitePrincipaleEtablissement' => '43.91B',
        'enseigne1Etablissement' => 'C2ME Montaigu',
        'uniteLegale' => [
            'denominationUniteLegale' => 'SARL C2ME',
            'categorieJuridiqueUniteLegale' => '5499',
            'dateCreationUniteLegale' => '2023-03-01',
        ],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'indiceRepetitionEtablissement' => 'BIS',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
            'codePostalEtablissement' => '85600',
            'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
        ],
    ]);

    expect($suggestion->toArray())->toMatchArray([
        'legal_name' => 'SARL C2ME',
        'trade_name' => 'C2ME Montaigu',
        'siren' => '732829320',
        'siret' => '73282932000074',
        'ape_code' => '43.91B',
        'legal_form' => '5499',
        'administrative_status' => 'A',
        'address' => [
            'line_1' => '12 BIS RUE DE LA GARE',
            'postal_code' => '85600',
            'city' => 'MONTAIGU-VENDEE',
            'country_code' => 'FR',
            'country' => 'France',
        ],
    ]);
});

it('keeps absent Sirene fields null instead of inventing values', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [],
    ]);

    expect($suggestion->legalName)->toBeNull()
        ->and($suggestion->siren)->toBeNull()
        ->and($suggestion->apeCode)->toBeNull()
        ->and($suggestion->address)->toBeNull()
        ->and($suggestion->administrativeStatus)->toBeNull();
});


it('applies only explicitly selected fields and preserves existing values by default', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'siren' => '732829320',
        'denominationUniteLegale' => 'SARL C2ME',
        'activitePrincipaleUniteLegale' => '43.91B',
    ]);

    $result = $suggestion->applySelectedFields(
        [
            'legal_name' => 'Nom saisi manuellement',
            'trade_name' => '',
            'siren' => '111111111',
            'website' => 'https://example.test',
        ],
        ['legal_name', 'trade_name', 'siren', 'ape_code', 'website'],
    );

    expect($result)->toMatchArray([
        'legal_name' => 'Nom saisi manuellement',
        'trade_name' => 'SARL C2ME',
        'siren' => '111111111',
        'ape_code' => '43.91B',
        'website' => 'https://example.test',
    ]);
});

it('overwrites an existing value only when that field is explicitly confirmed', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'siren' => '732829320',
        'denominationUniteLegale' => 'SARL C2ME',
    ]);

    $result = $suggestion->applySelectedFields(
        ['legal_name' => 'Ancienne raison sociale'],
        ['legal_name'],
        ['legal_name'],
    );

    expect($result['legal_name'])->toBe('SARL C2ME');
});

it('does not apply unknown or non-form fields from the suggestion', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'adresseEtablissement' => ['codePostalEtablissement' => '85600'],
    ]);

    $result = $suggestion->applySelectedFields(
        ['custom_fields' => ['keep' => 'value']],
        ['address', 'administrative_status', 'source', 'custom_fields'],
    );

    expect($result)->toBe(['custom_fields' => ['keep' => 'value']]);
});
