<?php

use App\Domains\Clients\Normalizers\CompanyNameNormalizer;

it('normalise la casse, les accents, les espaces et la ponctuation', function (): void {
    $normalizer = new CompanyNameNormalizer;

    expect($normalizer->normalize('  École  de l’Été & Fils  '))
        ->toBe('ecole de l ete et fils')
        ->and($normalizer->normalize('C2ME—BTP (France)'))
        ->toBe('c2me btp france');
});

it('conserve le nom complet normalisé et produit une variante sans forme juridique', function (): void {
    $normalizer = new CompanyNameNormalizer;

    expect($normalizer->normalize('SARL Dupont & Fils'))
        ->toBe('sarl dupont et fils')
        ->and($normalizer->normalizeWithoutLegalForm('SARL Dupont & Fils'))
        ->toBe('dupont et fils')
        ->and($normalizer->normalizeWithoutLegalForm('Dupont SAS'))
        ->toBe('dupont');
});

it('traite les formes juridiques longues usuelles', function (): void {
    $normalizer = new CompanyNameNormalizer;

    expect($normalizer->normalizeWithoutLegalForm('Société à Responsabilité Limitée C2ME'))
        ->toBe('c2me')
        ->and($normalizer->normalizeWithoutLegalForm('C2ME Société par Actions Simplifiée'))
        ->toBe('c2me');
});

it('ne supprime pas les mots significatifs de la dénomination', function (): void {
    $normalizer = new CompanyNameNormalizer;

    expect($normalizer->normalizeWithoutLegalForm('Société Générale'))
        ->toBe('societe generale')
        ->and($normalizer->normalizeWithoutLegalForm('Groupe SARL Dupont'))
        ->toBe('groupe sarl dupont');
});

it('normalise les ligatures et les caractères Unicode', function (): void {
    $normalizer = new CompanyNameNormalizer;

    expect($normalizer->normalize('Œuvres & Cie'))
        ->toBe('oeuvres et cie')
        ->and($normalizer->normalize('ÆRO ÉQUIPEMENTS'))
        ->toBe('aero equipements');
});

it('conserve le nom complet lorsque la valeur ne contient qu’une forme juridique', function (): void {
    $normalizer = new CompanyNameNormalizer;

    expect($normalizer->normalizeWithoutLegalForm('SARL'))
        ->toBe('sarl');
});
