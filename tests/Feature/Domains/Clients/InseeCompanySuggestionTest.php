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
