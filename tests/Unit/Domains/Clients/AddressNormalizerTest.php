<?php

use App\Domains\Clients\Normalizers\AddressNormalizer;

it('normalise une ligne d’adresse sans supposer un pays particulier', function (): void {
    $normalizer = new AddressNormalizer;

    expect($normalizer->normalizeLine(' 12   Rue de l’Église '))
        ->toBe('12 rue de l eglise')
        ->and($normalizer->normalizeLine('Av. de la République'))
        ->toBe('av de la republique')
        ->and($normalizer->normalizeLine('AV de la République'))
        ->toBe('av de la republique');
});

it('normalise les codes postaux français et étrangers', function (): void {
    $normalizer = new AddressNormalizer;

    expect($normalizer->normalizePostalCode(' 75 001 '))->toBe('75001')
        ->and($normalizer->normalizePostalCode('sw1a 1aa'))->toBe('SW1A1AA')
        ->and($normalizer->normalizePostalCode('   '))->toBeNull()
        ->and($normalizer->normalizePostalCode(null))->toBeNull();
});

it('normalise les villes et les pays', function (): void {
    $normalizer = new AddressNormalizer;

    expect($normalizer->normalizeCity('Saint-Étienne'))->toBe('saint etienne')
        ->and($normalizer->normalizeCity('  '))->toBeNull()
        ->and($normalizer->normalizeCountry('Côte d’Ivoire'))->toBe('cote d ivoire')
        ->and($normalizer->normalizeCountry(null))->toBeNull()
        ->and($normalizer->normalizeCountryCode(' fr '))->toBe('FR')
        ->and($normalizer->normalizeCountryCode(null))->toBeNull();
});
