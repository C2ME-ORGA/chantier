<?php

use App\\Domains\\Clients\\Services\\ClientIdentifierNormalizer;
use Illuminate\\Validation\\ValidationException;

it('normalizes and validates all supported client identifier fields', function (): void {
    $result = (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => '732 829 320',
        'siret' => '732 829 320 00074',
        'vat_number' => 'fr44 732.829.320',
        'email' => '  Contact@C2ME.FR ',
        'phone' => '02 51 00 12 34',
        'legal_name' => 'C2ME',
    ]);

    expect($result)->toMatchArray([
        'siren' => '732829320',
        'siret' => '73282932000074',
        'vat_number' => 'FR44732829320',
        'email' => 'contact@c2me.fr',
        'phone' => '+33251001234',
        'legal_name' => 'C2ME',
    ]);
});

it('validates the SIRET against the normalized SIREN', function (): void {
    expect(fn () => (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => '732 829 320',
        'siret' => '123 456 789 00012',
    ]))->toThrow(ValidationException::class);
});

it('rejects invalid identifiers after normalization', function (): void {
    expect(fn () => (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => '732 829 321',
    ]))->toThrow(ValidationException::class);
});

it('rejects invalid email and phone values with field validation errors', function (): void {
    try {
        (new ClientIdentifierNormalizer)->normalizeAndValidate([
            'email' => 'contact@@c2me.fr',
        ]);
        test()->fail('An invalid email should be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('email');
    }

    try {
        (new ClientIdentifierNormalizer)->normalizeAndValidate([
            'phone' => '02 51 ABC',
        ]);
        test()->fail('An invalid phone should be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('phone');
    }
});

it('keeps absent and empty optional fields nullable and preserves unrelated attributes', function (): void {
    $result = (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'email' => '',
        'phone' => null,
        'legal_name' => 'C2ME',
    ]);

    expect($result)->toMatchArray([
        'email' => null,
        'phone' => null,
        'legal_name' => 'C2ME',
    ]);
});

it('rejects non-string identifier values as validation errors', function (): void {
    expect(fn () => (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => 732829320,
    ]))->toThrow(ValidationException::class);
});
