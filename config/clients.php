<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Duplicate client scoring
    |--------------------------------------------------------------------------
    |
    | Weights are attached to stable signal codes produced by the duplicate
    | analyser. Several signals may share the same criterion: only the heaviest
    | signal of one criterion is retained. This prevents correlated signals
    | (full/base name, full identity/first/last, full address/locality, multiple
    | e-mails, etc.) from being counted more than once.
    |
    | Tie-break order for signals sharing one criterion:
    | 1. highest weight;
    | 2. highest explicit priority;
    | 3. alphabetical signal code.
    |
    | The sum is then capped per family and finally capped at 100.
    |
    */

    'duplicates' => [

        'signals' => [
            'legal_identifier.siren.same' => [
                'family' => 'legal_identifier',
                'criterion' => 'legal.siren',
                'weight' => 40,
                'priority' => 100,
            ],
            'legal_identifier.vat_number.same' => [
                'family' => 'legal_identifier',
                'criterion' => 'legal.vat',
                'weight' => 25,
                'priority' => 90,
            ],
            'legal_identifier.siret.same' => [
                'family' => 'legal_identifier',
                'criterion' => 'legal.siret',
                'weight' => 20,
                'priority' => 80,
            ],
            'company_name.legal_name.same' => [
                'family' => 'company_name',
                'criterion' => 'company.legal_name',
                'weight' => 20,
                'priority' => 90,
            ],
            'company_name.legal_name_without_legal_form.same' => [
                'family' => 'company_name',
                'criterion' => 'company.legal_name',
                'weight' => 25,
                'priority' => 100,
            ],
            'trade_name.same' => [
                'family' => 'company_name',
                'criterion' => 'company.trade_name',
                'weight' => 12,
                'priority' => 80,
            ],
            'establishment.name.same' => [
                'family' => 'company_name',
                'criterion' => 'company.establishment_name',
                'weight' => 8,
                'priority' => 70,
            ],
            'person_identity.full_name.same' => [
                'family' => 'person_identity',
                'criterion' => 'person.identity',
                'weight' => 35,
                'priority' => 100,
            ],
            'person_identity.last_name.same' => [
                'family' => 'person_identity',
                'criterion' => 'person.identity',
                'weight' => 25,
                'priority' => 90,
            ],
            'person_identity.first_name.same' => [
                'family' => 'person_identity',
                'criterion' => 'person.identity',
                'weight' => 20,
                'priority' => 80,
            ],
            'address.full.same' => [
                'family' => 'address',
                'criterion' => 'address',
                'weight' => 12,
                'priority' => 100,
            ],
            'address.locality.same' => [
                'family' => 'address',
                'criterion' => 'address',
                'weight' => 4,
                'priority' => 80,
            ],
            'address.line1.same' => [
                'family' => 'address',
                'criterion' => 'address',
                'weight' => 4,
                'priority' => 70,
            ],
            'email.same' => [
                'family' => 'email',
                'criterion' => 'email',
                'weight' => 15,
                'priority' => 100,
            ],
            'phone.same' => [
                'family' => 'phone',
                'criterion' => 'phone',
                'weight' => 8,
                'priority' => 100,
            ],
            'website.same' => [
                'family' => 'website',
                'criterion' => 'website',
                'weight' => 8,
                'priority' => 100,
            ],
        ],

        'family_caps' => [
            'legal_identifier' => 60,
            'company_name' => 45,
            'person_identity' => 35,
            'address' => 12,
            'email' => 15,
            'phone' => 8,
            'website' => 8,
        ],

        'thresholds' => [
            'certain' => 90,
            'probable' => 70,
            'possible' => 40,
        ],

    ],

];
