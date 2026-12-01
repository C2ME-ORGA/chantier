<?php

use App\Domains\Clients\Rules\EmailRule;
use App\Domains\Clients\Rules\PhoneRule;
use App\Domains\Clients\Rules\SirenRule;
use App\Domains\Clients\Rules\SiretRule;
use App\Domains\Clients\Rules\VatNumberRule;

function validateClientIdentifierRule(object $rule, mixed $value): array
{
    $errors = [];

    $rule->validate('identifier', $value, function (string $message) use (&$errors): void {
        $errors[] = $message;
    });

    return $errors;
}

it('accepte un SIREN de neuf chiffres avec une clé Luhn valide', function (): void {
    expect(validateClientIdentifierRule(new SirenRule, '732 829 320'))->toBe([]);
});

it('refuse un SIREN de longueur incorrecte', function (): void {
    expect(validateClientIdentifierRule(new SirenRule, '73282932'))->not->toBe([]);
});

it('refuse un SIREN dont la clé Luhn est invalide', function (): void {
    expect(validateClientIdentifierRule(new SirenRule, '732829321'))->not->toBe([]);
});

it('accepte un SIRET de quatorze chiffres avec une clé Luhn valide', function (): void {
    expect(validateClientIdentifierRule(new SiretRule, '732 829 320 00074'))->toBe([]);
});

it('refuse un SIRET de longueur incorrecte', function (): void {
    expect(validateClientIdentifierRule(new SiretRule, '7328293200007'))->not->toBe([]);
});

it('refuse un SIRET dont la clé Luhn est invalide', function (): void {
    expect(validateClientIdentifierRule(new SiretRule, '73282932000075'))->not->toBe([]);
});

it('vérifie la cohérence du SIRET avec le SIREN de la société', function (): void {
    expect(validateClientIdentifierRule(new SiretRule('732829320'), '73282932000074'))->toBe([])
        ->and(validateClientIdentifierRule(new SiretRule('123456789'), '73282932000074'))->not->toBe([]);
});

it('accepte un numéro de TVA français avec une clé correcte', function (): void {
    expect(validateClientIdentifierRule(new VatNumberRule, 'FR44 732 829 320'))->toBe([]);
});

it('refuse un numéro de TVA français avec une clé incorrecte', function (): void {
    expect(validateClientIdentifierRule(new VatNumberRule, 'FR40 732 829 320'))->not->toBe([]);
});

it('refuse un préfixe de TVA qui ne correspond pas à un pays pris en charge', function (): void {
    expect(validateClientIdentifierRule(new VatNumberRule, 'ZZ123456789'))->not->toBe([]);
});

it('accepte la structure normalisée d’un numéro de TVA européen hors France', function (): void {
    expect(validateClientIdentifierRule(new VatNumberRule, 'DE123456789'))->toBe([]);
});

it('refuse une valeur non textuelle pour les identifiants', function (): void {
    expect(validateClientIdentifierRule(new SirenRule, 732829320))->not->toBe([]);
});


it('validates normalized email addresses with a reusable Laravel rule', function (): void {
    expect(validateClientIdentifierRule(new EmailRule, 'contact@c2me.fr'))->toBe([])
        ->and(validateClientIdentifierRule(new EmailRule, 'contact@@c2me.fr'))->not->toBe([]);
});

it('validates normalized phone numbers with a reusable E.164 Laravel rule', function (): void {
    expect(validateClientIdentifierRule(new PhoneRule, '+33251001234'))->toBe([])
        ->and(validateClientIdentifierRule(new PhoneRule, '0251001234'))->not->toBe([]);
});
