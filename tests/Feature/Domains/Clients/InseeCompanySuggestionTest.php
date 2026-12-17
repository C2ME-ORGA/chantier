<?php

use App\Domains\Clients\Data\InseeCompanySuggestion;
use App\Domains\Clients\Data\InseeFieldDecision as Decision;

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

    expect($suggestion->toArray())->toBe([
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
    ]);
});

it('keeps trade name null when the legal unit only provides a legal name', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'denominationUniteLegale' => 'SARL C2ME',
        'denominationUsuelle1UniteLegale' => '   ',
    ]);

    expect($suggestion->legalName)->toBe('SARL C2ME')
        ->and($suggestion->tradeName)->toBeNull();
});

it('does not use nomUsageUniteLegale as a company trade name', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'denominationUniteLegale' => 'SARL C2ME',
        'nomUsageUniteLegale' => 'C2ME USAGE',
    ]);

    expect($suggestion->tradeName)->toBeNull();
});

it('maps establishment identity and French address with separate administrative statuses', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'etatAdministratifEtablissement' => 'F',
        'activitePrincipaleEtablissement' => '43.91C',
        'denominationUsuelleEtablissement' => 'C2ME Montaigu',
        'enseigne1Etablissement' => 'ENSEIGNE A NE PAS REPRENDRE',
        'uniteLegale' => [
            'siren' => '732829320',
            'denominationUniteLegale' => 'SARL C2ME',
            'denominationUsuelle1UniteLegale' => 'C2ME',
            'categorieJuridiqueUniteLegale' => '5499',
            'activitePrincipaleUniteLegale' => '43.91B',
            'etatAdministratifUniteLegale' => 'A',
            'dateCreationUniteLegale' => '2023-03-01',
        ],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'indiceRepetitionEtablissement' => 'BIS',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
            'complementAdresseEtablissement' => 'BATIMENT B',
            'distributionSpecialeEtablissement' => 'BP 12',
            'codePostalEtablissement' => '85600',
            'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
        ],
    ]);

    expect($suggestion->toArray())->toBe([
        'legal_name' => 'SARL C2ME',
        'trade_name' => 'C2ME Montaigu',
        'siren' => '732829320',
        'siret' => '73282932000074',
        'ape_code' => '43.91C',
        'legal_form_code' => '5499',
        'legal_unit_administrative_status' => 'A',
        'establishment_administrative_status' => 'F',
        'incorporation_date' => '2023-03-01',
        'address' => [
            'line_1' => '12 BIS RUE DE LA GARE',
            'line_2' => 'BATIMENT B',
            'line_3' => 'BP 12',
            'postal_code' => '85600',
            'city' => 'MONTAIGU-VENDEE',
            'country_code' => 'FR',
            'country' => 'France',
        ],
        'is_head_office' => null,
        'source' => 'INSEE',
    ]);
});

it('falls back to the legal unit trade name without using establishment signage', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'denominationUsuelleEtablissement' => '   ',
        'enseigne1Etablissement' => 'C2ME Montaigu',
        'uniteLegale' => [
            'siren' => '732829320',
            'denominationUniteLegale' => 'SARL C2ME',
            'denominationUsuelle1UniteLegale' => 'C2ME',
        ],
        'adresseEtablissement' => [],
    ]);

    expect($suggestion->legalName)->toBe('SARL C2ME')
        ->and($suggestion->tradeName)->toBe('C2ME')
        ->and($suggestion->address)->toBeNull();
});

it('falls back to the legal unit APE when the establishment APE is blank', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'activitePrincipaleEtablissement' => '   ',
        'uniteLegale' => [
            'activitePrincipaleUniteLegale' => '43.91B',
        ],
    ]);

    expect($suggestion->apeCode)->toBe('43.91B');
});

it('drops identifiers when legal unit and establishment SIREN disagree', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siren' => '123456782',
        'siret' => '12345678200010',
        'uniteLegale' => [
            'siren' => '732829320',
        ],
    ]);

    expect($suggestion->siren)->toBeNull()
        ->and($suggestion->siret)->toBeNull();
});

it('drops identifiers when the SIRET prefix disagrees with the SIREN', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siren' => '732829320',
        'siret' => '12345678200010',
        'uniteLegale' => [
            'siren' => '732829320',
        ],
    ]);

    expect($suggestion->siren)->toBeNull()
        ->and($suggestion->siret)->toBeNull();
});

it('normalizes valid SIREN and SIRET separators before proposing them', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siren' => '732 829 320',
        'siret' => '732 829 320 00074',
        'uniteLegale' => [
            'siren' => '732.829.320',
        ],
    ]);

    expect($suggestion->siren)->toBe('732829320')
        ->and($suggestion->siret)->toBe('73282932000074');
});

it('does not propose an invalid SIREN', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'siren' => '732829321',
    ]);

    expect($suggestion->siren)->toBeNull();
});

it('keeps a valid SIREN when the SIRET is invalid', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siren' => '732829320',
        'siret' => '73282932000075',
        'uniteLegale' => [
            'siren' => '732829320',
        ],
    ]);

    expect($suggestion->siren)->toBe('732829320')
        ->and($suggestion->siret)->toBeNull();
});

it('derives the SIREN from a valid SIRET when supplied SIREN values are invalid', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siren' => '732829321',
        'siret' => '73282932000074',
        'uniteLegale' => [
            'siren' => '732829321',
        ],
    ]);

    expect($suggestion->siren)->toBe('732829320')
        ->and($suggestion->siret)->toBe('73282932000074');
});

it('does not extract a SIREN from an invalid SIRET', function (): void {
    $invalidChecksum = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000075',
        'uniteLegale' => [],
    ]);

    $invalidLength = InseeCompanySuggestion::fromEstablishment([
        'siret' => '7328293200007',
        'uniteLegale' => [],
    ]);

    expect($invalidChecksum->siren)->toBeNull()
        ->and($invalidChecksum->siret)->toBeNull()
        ->and($invalidLength->siren)->toBeNull()
        ->and($invalidLength->siret)->toBeNull();
});

it('falls back to the normalized establishment SIREN when the legal unit SIREN is blank', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siren' => ' 732829320 ',
        'siret' => '73282932000074',
        'uniteLegale' => [
            'siren' => '   ',
        ],
    ]);

    expect($suggestion->siren)->toBe('732829320')
        ->and($suggestion->siret)->toBe('73282932000074');
});

it('maps a partial French address and preserves postal code leading zeros', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'codePostalEtablissement' => '06000',
            'libelleCommuneEtablissement' => 'NICE',
        ],
    ]);

    expect($suggestion->address)->toBe([
        'line_1' => null,
        'line_2' => null,
        'line_3' => null,
        'postal_code' => '06000',
        'city' => 'NICE',
        'country_code' => 'FR',
        'country' => 'France',
    ]);
});

it('includes street number ranges in the formatted address line', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [
            'siren' => '732829320',
        ],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'dernierNumeroVoieEtablissement' => '14',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
        ],
    ]);

    expect($suggestion->address['line_1'])->toBe('12-14 RUE DE LA GARE');
});

it('formats a simple street number', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
        ],
    ]);

    expect($suggestion->address['line_1'])->toBe('12 RUE DE LA GARE');
});

it('preserves repetitions on both ends of a street number range', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'indiceRepetitionEtablissement' => 'A',
            'dernierNumeroVoieEtablissement' => '14',
            'indiceRepetitionDernierNumeroVoieEtablissement' => 'B',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
        ],
    ]);

    expect($suggestion->address['line_1'])->toBe('12 A-14 B RUE DE LA GARE');
});

it('formats a street line without number when no number is supplied', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'indiceRepetitionEtablissement' => 'BIS',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
        ],
    ]);

    expect($suggestion->address['line_1'])->toBe('RUE DE LA GARE');
});

it('maps a foreign address without inventing an ISO country code', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [
            'siren' => '732829320',
        ],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '10',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DU LAC',
            'codePostalEtablissement' => '1201',
            'libelleCommuneEtrangerEtablissement' => 'GENEVE',
            'codePaysEtrangerEtablissement' => '99224',
            'libellePaysEtrangerEtablissement' => 'SUISSE',
        ],
    ]);

    expect($suggestion->address)->toBe([
        'line_1' => '10 RUE DU LAC',
        'line_2' => null,
        'line_3' => null,
        'postal_code' => '1201',
        'city' => 'GENEVE',
        'country_code' => null,
        'country' => 'SUISSE',
    ]);
});

it('does not infer France when the foreign country code is incomplete', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '10',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DU LAC',
            'codePostalEtablissement' => '1201',
            'codePaysEtrangerEtablissement' => '99224',
        ],
    ]);

    expect($suggestion->address)->toBe([
        'line_1' => '10 RUE DU LAC',
        'line_2' => null,
        'line_3' => null,
        'postal_code' => '1201',
        'city' => null,
        'country_code' => null,
        'country' => null,
    ]);
});

it('does not infer a country when only a foreign commune is present', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'libelleCommuneEtrangerEtablissement' => 'GENEVE',
        ],
    ]);

    expect($suggestion->address)->toBe([
        'line_1' => null,
        'line_2' => null,
        'line_3' => null,
        'postal_code' => null,
        'city' => 'GENEVE',
        'country_code' => null,
        'country' => null,
    ]);
});

it('does not default to France when no reliable country indicator is present', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
        ],
    ]);

    expect($suggestion->address)->toBe([
        'line_1' => '12 RUE DE LA GARE',
        'line_2' => null,
        'line_3' => null,
        'postal_code' => null,
        'city' => null,
        'country_code' => null,
        'country' => null,
    ]);
});

it('marks an address as French when a reliable French commune indicator is present', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'codeCommuneEtablissement' => '85191',
            'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
        ],
    ]);

    expect($suggestion->address)->toBe([
        'line_1' => null,
        'line_2' => null,
        'line_3' => null,
        'postal_code' => null,
        'city' => 'MONTAIGU-VENDEE',
        'country_code' => 'FR',
        'country' => 'France',
    ]);
});

it('keeps absent Sirene fields null instead of inventing values', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [],
    ]);

    expect($suggestion->legalName)->toBeNull()
        ->and($suggestion->tradeName)->toBeNull()
        ->and($suggestion->siren)->toBe('732829320')
        ->and($suggestion->siret)->toBe('73282932000074')
        ->and($suggestion->apeCode)->toBeNull()
        ->and($suggestion->legalFormCode)->toBeNull()
        ->and($suggestion->legalUnitAdministrativeStatus)->toBeNull()
        ->and($suggestion->establishmentAdministrativeStatus)->toBeNull()
        ->and($suggestion->incorporationDate)->toBeNull()
        ->and($suggestion->address)->toBeNull();
});

it('treats non-string values and blank strings as absent Sirene data', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => 73282932000074,
        'siren' => '   ',
        'etatAdministratifEtablissement' => true,
        'activitePrincipaleEtablissement' => 43.91,
        'denominationUsuelleEtablissement' => ['C2ME'],
        'uniteLegale' => [
            'siren' => 732829320,
            'denominationUniteLegale' => '  SARL C2ME  ',
            'categorieJuridiqueUniteLegale' => 5499,
            'dateCreationUniteLegale' => 20230301,
        ],
        'adresseEtablissement' => [
            'codePostalEtablissement' => 6000,
            'libelleCommuneEtablissement' => false,
            'complementAdresseEtablissement' => '  BATIMENT B  ',
        ],
    ]);

    expect($suggestion->legalName)->toBe('SARL C2ME')
        ->and($suggestion->tradeName)->toBeNull()
        ->and($suggestion->siren)->toBeNull()
        ->and($suggestion->siret)->toBeNull()
        ->and($suggestion->apeCode)->toBeNull()
        ->and($suggestion->legalFormCode)->toBeNull()
        ->and($suggestion->incorporationDate)->toBeNull()
        ->and($suggestion->establishmentAdministrativeStatus)->toBeNull()
        ->and($suggestion->address)->toBe([
            'line_1' => null,
            'line_2' => 'BATIMENT B',
            'line_3' => null,
            'postal_code' => null,
            'city' => null,
            'country_code' => null,
            'country' => null,
        ]);
});

it('applies mixed company decisions and reports applied, kept and ignored fields', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'siren' => '732829320',
        'denominationUniteLegale' => 'SARL C2ME',
        'denominationUsuelle1UniteLegale' => 'C2ME',
        'activitePrincipaleUniteLegale' => '43.91B',
        'dateCreationUniteLegale' => '2023-03-01',
    ]);

    $result = $suggestion->applySelectedFields(
        [
            'legal_name' => 'Nom saisi manuellement',
            'trade_name' => '',
            'siren' => '111111111',
            'siret' => '73282932000074',
            'ape_code' => null,
            'incorporation_date' => '2020-01-01',
            'website' => 'https://example.test',
            'custom_fields' => ['keep' => 'value'],
        ],
        [
            'legal_name' => Decision::Replace,
            'trade_name' => Decision::CompleteIfEmpty,
            'siren' => Decision::Keep,
            'siret' => Decision::Replace,
            'ape_code' => 'complete_if_empty',
            'incorporation_date' => Decision::CompleteIfEmpty,
        ],
    );

    expect($result->values)->toBe([
        'legal_name' => 'SARL C2ME',
        'trade_name' => 'C2ME',
        'siren' => '111111111',
        'siret' => '73282932000074',
        'ape_code' => '43.91B',
        'incorporation_date' => '2020-01-01',
        'website' => 'https://example.test',
        'custom_fields' => ['keep' => 'value'],
    ]);
    expect($result->appliedFields)->toBe(['legal_name', 'trade_name', 'ape_code']);
    expect($result->keptFields)->toBe(['siren', 'incorporation_date']);
    expect($result->ignoredFields)->toBe(['siret' => 'proposal_missing']);
});

it('preserves existing company values when decisions keep or complete without replacement confirmation', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'denominationUniteLegale' => 'SARL C2ME',
        'denominationUsuelle1UniteLegale' => 'C2ME',
    ]);

    $result = $suggestion->applySelectedFields(
        [
            'legal_name' => 'Nom existant',
            'trade_name' => 'Nom commercial existant',
        ],
        [
            'legal_name' => Decision::CompleteIfEmpty,
            'trade_name' => Decision::Keep,
        ],
    );

    expect($result->values)->toBe([
        'legal_name' => 'Nom existant',
        'trade_name' => 'Nom commercial existant',
    ]);
    expect($result->appliedFields)->toBe([]);
    expect($result->keptFields)->toBe(['legal_name', 'trade_name']);
    expect($result->ignoredFields)->toBe([]);
});

it('rejects non-whitelisted fields and invalid decisions without changing state', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'uniteLegale' => [
            'siren' => '732829320',
            'denominationUniteLegale' => 'SARL C2ME',
            'denominationUsuelle1UniteLegale' => 'C2ME',
            'categorieJuridiqueUniteLegale' => '5499',
            'activitePrincipaleUniteLegale' => '43.91B',
            'etatAdministratifUniteLegale' => 'A',
        ],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
        ],
    ]);

    $current = [
        'legal_name' => 'Nom existant',
        'address' => ['line_1' => 'Adresse existante'],
        'administrative_status' => 'manual',
        'legal_unit_administrative_status' => 'X',
        'establishment_administrative_status' => 'Y',
        'source' => 'manual',
        'legal_form' => 'SARL',
        'legal_form_code' => '9999',
        'custom_fields' => ['keep' => 'value'],
        'website' => 'https://example.test',
    ];

    $result = $suggestion->applySelectedFields($current, [
        'address' => Decision::Replace,
        'administrative_status' => Decision::Replace,
        'legal_unit_administrative_status' => Decision::Replace,
        'establishment_administrative_status' => Decision::Replace,
        'source' => Decision::Replace,
        'legal_form' => Decision::Replace,
        'legal_form_code' => Decision::Replace,
        'custom_fields' => Decision::Replace,
        'website' => Decision::Replace,
        'legal_name' => 'overwrite',
    ]);

    expect($result->values)->toBe($current);
    expect($result->appliedFields)->toBe([]);
    expect($result->keptFields)->toBe([]);
    expect($result->ignoredFields)->toBe([
        'address' => 'field_not_allowed',
        'administrative_status' => 'field_not_allowed',
        'legal_unit_administrative_status' => 'field_not_allowed',
        'establishment_administrative_status' => 'field_not_allowed',
        'source' => 'field_not_allowed',
        'legal_form' => 'field_not_allowed',
        'legal_form_code' => 'field_not_allowed',
        'custom_fields' => 'field_not_allowed',
        'website' => 'field_not_allowed',
        'legal_name' => 'decision_invalid',
    ]);
});

it('applies selected address subfields while preserving unrelated address data', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
            'complementAdresseEtablissement' => 'BATIMENT B',
            'distributionSpecialeEtablissement' => 'BP 12',
            'codePostalEtablissement' => '85600',
            'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
        ],
    ]);

    $result = $suggestion->applySelectedAddressFields(
        [
            'label' => 'Siège',
            'line_1' => 'Ancienne rue',
            'line_2' => '',
            'line_3' => '   ',
            'postal_code' => null,
            'city' => 'Ancienne ville',
            'country_code' => 'FR',
            'country' => 'France',
            'client_establishment_id' => 42,
            'types' => [['client_address_type_id' => 1, 'is_primary' => true]],
            'is_primary' => true,
            'custom_key' => 'preserved',
        ],
        [
            'label' => Decision::Replace,
            'line_1' => Decision::CompleteIfEmpty,
            'line_2' => Decision::CompleteIfEmpty,
            'line_3' => Decision::CompleteIfEmpty,
            'postal_code' => Decision::CompleteIfEmpty,
            'city' => Decision::Replace,
            'country_code' => Decision::CompleteIfEmpty,
            'country' => Decision::Keep,
            'client_establishment_id' => Decision::Replace,
            'types' => Decision::Replace,
            'is_primary' => Decision::Replace,
            'custom_key' => Decision::Replace,
        ],
    );

    expect($result->values)->toBe([
        'label' => 'Siège',
        'line_1' => 'Ancienne rue',
        'line_2' => 'BATIMENT B',
        'line_3' => 'BP 12',
        'postal_code' => '85600',
        'city' => 'MONTAIGU-VENDEE',
        'country_code' => 'FR',
        'country' => 'France',
        'client_establishment_id' => 42,
        'types' => [['client_address_type_id' => 1, 'is_primary' => true]],
        'is_primary' => true,
        'custom_key' => 'preserved',
    ]);
    expect($result->appliedFields)->toBe(['line_2', 'line_3', 'postal_code', 'city']);
    expect($result->keptFields)->toBe(['line_1', 'country_code', 'country']);
    expect($result->ignoredFields)->toBe([
        'label' => 'field_not_allowed',
        'client_establishment_id' => 'field_not_allowed',
        'types' => 'field_not_allowed',
        'is_primary' => 'field_not_allowed',
        'custom_key' => 'field_not_allowed',
    ]);
});

it('never erases an existing address field when the proposal is missing', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'uniteLegale' => [],
        'adresseEtablissement' => [
            'codePostalEtablissement' => '85600',
            'libelleCommuneEtablissement' => 'MONTAIGU-VENDEE',
        ],
    ]);

    $result = $suggestion->applySelectedAddressFields(
        [
            'label' => 'Siège',
            'line_1' => 'Adresse saisie',
            'postal_code' => '99999',
            'city' => 'Ville saisie',
        ],
        [
            'line_1' => Decision::Replace,
            'postal_code' => Decision::Replace,
            'city' => Decision::CompleteIfEmpty,
        ],
    );

    expect($result->values)->toBe([
        'label' => 'Siège',
        'line_1' => 'Adresse saisie',
        'postal_code' => '85600',
        'city' => 'Ville saisie',
    ]);
    expect($result->appliedFields)->toBe(['postal_code']);
    expect($result->keptFields)->toBe(['city']);
    expect($result->ignoredFields)->toBe(['line_1' => 'proposal_missing']);
});

it('leaves the current address untouched when the suggestion has no address', function (): void {
    $suggestion = InseeCompanySuggestion::fromLegalUnit([
        'denominationUniteLegale' => 'SARL C2ME',
    ]);

    $current = [
        'label' => 'Siège',
        'line_1' => 'Adresse saisie',
        'city' => 'Ville saisie',
        'types' => [['client_address_type_id' => 1]],
    ];

    $result = $suggestion->applySelectedAddressFields($current, [
        'line_1' => Decision::Replace,
        'city' => Decision::CompleteIfEmpty,
        'label' => Decision::Replace,
    ]);

    expect($result->values)->toBe($current);
    expect($result->appliedFields)->toBe([]);
    expect($result->keptFields)->toBe([]);
    expect($result->ignoredFields)->toBe([
        'line_1' => 'proposal_missing',
        'city' => 'proposal_missing',
        'label' => 'field_not_allowed',
    ]);
});

it('exposes the establishment head office flag from etablissementSiege only when boolean', function (): void {
    $headOffice = InseeCompanySuggestion::fromEstablishment([
        'etablissementSiege' => true,
    ]);
    $notHeadOffice = InseeCompanySuggestion::fromEstablishment([
        'etablissementSiege' => false,
    ]);
    $missing = InseeCompanySuggestion::fromEstablishment([]);
    $nonBoolean = InseeCompanySuggestion::fromEstablishment([
        'etablissementSiege' => 'true',
    ]);
    $legalUnit = InseeCompanySuggestion::fromLegalUnit([
        'denominationUniteLegale' => 'SARL C2ME',
    ]);

    expect($headOffice->isHeadOffice)->toBeTrue()
        ->and($notHeadOffice->isHeadOffice)->toBeFalse()
        ->and($missing->isHeadOffice)->toBeNull()
        ->and($nonBoolean->isHeadOffice)->toBeNull()
        ->and($legalUnit->isHeadOffice)->toBeNull();
});

it('proposes the establishment name following approved fallback order', function (): void {
    $usualDenomination = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'denominationUsuelleEtablissement' => 'C2ME Montaigu',
        'uniteLegale' => [
            'siren' => '732829320',
            'denominationUniteLegale' => 'SARL C2ME',
            'denominationUsuelle1UniteLegale' => 'C2ME',
        ],
    ]);
    $unitTradeName = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'denominationUsuelleEtablissement' => '   ',
        'uniteLegale' => [
            'siren' => '732829320',
            'denominationUniteLegale' => 'SARL C2ME',
            'denominationUsuelle1UniteLegale' => 'C2ME',
        ],
    ]);
    $legalName = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'uniteLegale' => [
            'siren' => '732829320',
            'denominationUniteLegale' => 'SARL C2ME',
        ],
    ]);

    $applyName = fn (InseeCompanySuggestion $suggestion): mixed => $suggestion
        ->applySelectedEstablishmentFields(['name' => ''], ['name' => Decision::CompleteIfEmpty])
        ->values['name'];

    expect($applyName($usualDenomination))->toBe('C2ME Montaigu')
        ->and($applyName($unitTradeName))->toBe('C2ME')
        ->and($applyName($legalName))->toBe('SARL C2ME');
});

it('applies only whitelisted establishment fields and preserves the searched SIRET', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'etablissementSiege' => true,
        'denominationUsuelleEtablissement' => 'C2ME Montaigu',
        'uniteLegale' => [
            'siren' => '732829320',
            'denominationUniteLegale' => 'SARL C2ME',
            'activitePrincipaleUniteLegale' => '43.91B',
        ],
        'adresseEtablissement' => [
            'numeroVoieEtablissement' => '12',
            'typeVoieEtablissement' => 'RUE',
            'libelleVoieEtablissement' => 'DE LA GARE',
        ],
    ]);

    $current = [
        'name' => 'Ancien nom',
        'siret' => '73282932000074',
        'is_head_office' => false,
        'legal_name' => 'Valeur manuelle',
        'address' => ['line_1' => 'Adresse manuelle'],
        'website' => 'https://example.test',
    ];

    $result = $suggestion->applySelectedEstablishmentFields($current, [
        'name' => Decision::Replace,
        'is_head_office' => Decision::Replace,
        'siret' => Decision::Replace,
        'legal_name' => Decision::Replace,
        'ape_code' => Decision::Replace,
        'address' => Decision::Replace,
        'source' => Decision::Replace,
    ]);

    expect($result->values)->toBe([
        'name' => 'C2ME Montaigu',
        'siret' => '73282932000074',
        'is_head_office' => true,
        'legal_name' => 'Valeur manuelle',
        'address' => ['line_1' => 'Adresse manuelle'],
        'website' => 'https://example.test',
    ]);
    expect($result->appliedFields)->toBe(['name', 'is_head_office']);
    expect($result->keptFields)->toBe([]);
    expect($result->ignoredFields)->toBe([
        'siret' => 'field_not_allowed',
        'legal_name' => 'field_not_allowed',
        'ape_code' => 'field_not_allowed',
        'address' => 'field_not_allowed',
        'source' => 'field_not_allowed',
    ]);
});

it('keeps an existing false head office toggle with complete_if_empty and ignores a missing name proposal', function (): void {
    $suggestion = InseeCompanySuggestion::fromEstablishment([
        'siret' => '73282932000074',
        'siren' => '732829320',
        'etablissementSiege' => true,
        'uniteLegale' => [
            'siren' => '732829320',
        ],
    ]);

    $result = $suggestion->applySelectedEstablishmentFields(
        [
            'name' => 'Nom conservé',
            'siret' => '73282932000074',
            'is_head_office' => false,
        ],
        [
            'name' => Decision::Replace,
            'is_head_office' => Decision::CompleteIfEmpty,
        ],
    );

    expect($result->values)->toBe([
        'name' => 'Nom conservé',
        'siret' => '73282932000074',
        'is_head_office' => false,
    ]);
    expect($result->appliedFields)->toBe([]);
    expect($result->keptFields)->toBe(['is_head_office']);
    expect($result->ignoredFields)->toBe(['name' => 'proposal_missing']);
});
