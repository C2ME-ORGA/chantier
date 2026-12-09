<?php

use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Services\ClientCustomFieldValueNormalizer;
use Illuminate\Validation\ValidationException;

function customFieldNormalizerDefinition(string $type, array $options = []): ClientCustomFieldDefinition
{
    $definition = new ClientCustomFieldDefinition;
    $definition->forceFill([
        'code' => 'champ_test',
        'label' => 'Champ test',
        'type' => $type,
        'scope' => 'all',
        'options' => $options === [] ? null : $options,
    ]);

    return $definition;
}

it('traite null, la chaîne vide et les espaces comme une absence de valeur', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;
    $definition = customFieldNormalizerDefinition('text');

    expect($normalizer->normalize($definition, null))->toBeNull()
        ->and($normalizer->normalize($definition, ''))->toBeNull()
        ->and($normalizer->normalize($definition, '   '))->toBeNull()
        ->and($normalizer->normalize(customFieldNormalizerDefinition('integer'), 0))->not->toBeNull()
        ->and($normalizer->normalize(customFieldNormalizerDefinition('boolean'), false))->not->toBeNull();
});

it('normalise le texte court et le texte long', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;

    expect($normalizer->normalize(customFieldNormalizerDefinition('text'), '  bonjour  '))
        ->toBe(['column' => 'value_text', 'value' => 'bonjour'])
        ->and($normalizer->normalize(customFieldNormalizerDefinition('long_text'), 'ligne longue'))
        ->toBe(['column' => 'value_text', 'value' => 'ligne longue']);
});

it('normalise les entiers et refuse les valeurs non entières', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;
    $definition = customFieldNormalizerDefinition('integer');

    expect($normalizer->normalize($definition, 0))->toBe(['column' => 'value_integer', 'value' => 0])
        ->and($normalizer->normalize($definition, '42'))->toBe(['column' => 'value_integer', 'value' => 42])
        ->and($normalizer->normalize($definition, '-7'))->toBe(['column' => 'value_integer', 'value' => -7]);

    expect(fn () => $normalizer->normalize($definition, '1.5'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, 'abc'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, true))->toThrow(ValidationException::class);
});

it('normalise les décimaux sur quatre décimales et respecte decimal(18,4)', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;
    $definition = customFieldNormalizerDefinition('decimal');

    expect($normalizer->normalize($definition, '0'))->toBe(['column' => 'value_decimal', 'value' => '0.0000'])
        ->and($normalizer->normalize($definition, '12.3'))->toBe(['column' => 'value_decimal', 'value' => '12.3000'])
        ->and($normalizer->normalize($definition, '-12.3456'))->toBe(['column' => 'value_decimal', 'value' => '-12.3456'])
        ->and($normalizer->normalize($definition, '-0.0'))->toBe(['column' => 'value_decimal', 'value' => '0.0000'])
        ->and($normalizer->normalize($definition, 123.45))->toBe(['column' => 'value_decimal', 'value' => '123.4500'])
        ->and($normalizer->normalize($definition, '12345678901234.5678'))
        ->toBe(['column' => 'value_decimal', 'value' => '12345678901234.5678']);

    expect(fn () => $normalizer->normalize($definition, '1.23456'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, '123456789012345.0'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, '1e3'))->toThrow(ValidationException::class);
});

it('normalise les dates au format AAAA-MM-JJ', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;
    $definition = customFieldNormalizerDefinition('date');

    expect($normalizer->normalize($definition, '2026-02-28'))->toBe(['column' => 'value_date', 'value' => '2026-02-28'])
        ->and($normalizer->normalize($definition, new DateTimeImmutable('2026-03-15')))
        ->toBe(['column' => 'value_date', 'value' => '2026-03-15']);

    expect(fn () => $normalizer->normalize($definition, '2026-02-30'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, '15/03/2026'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, '2026-3-5'))->toThrow(ValidationException::class);
});

it('normalise les booléens sans confondre faux et absence', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;
    $definition = customFieldNormalizerDefinition('boolean');

    expect($normalizer->normalize($definition, false))->toBe(['column' => 'value_boolean', 'value' => false])
        ->and($normalizer->normalize($definition, 0))->toBe(['column' => 'value_boolean', 'value' => false])
        ->and($normalizer->normalize($definition, '0'))->toBe(['column' => 'value_boolean', 'value' => false])
        ->and($normalizer->normalize($definition, 'false'))->toBe(['column' => 'value_boolean', 'value' => false])
        ->and($normalizer->normalize($definition, 'off'))->toBe(['column' => 'value_boolean', 'value' => false])
        ->and($normalizer->normalize($definition, true))->toBe(['column' => 'value_boolean', 'value' => true])
        ->and($normalizer->normalize($definition, 1))->toBe(['column' => 'value_boolean', 'value' => true])
        ->and($normalizer->normalize($definition, '1'))->toBe(['column' => 'value_boolean', 'value' => true])
        ->and($normalizer->normalize($definition, 'true'))->toBe(['column' => 'value_boolean', 'value' => true]);

    expect(fn () => $normalizer->normalize($definition, 'peut-être'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, 2))->toThrow(ValidationException::class);
});

it('normalise les listes de choix et contrôle l’état des options', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;
    $definition = customFieldNormalizerDefinition('select', [
        ['value' => 'btp', 'label' => 'BTP', 'is_active' => true],
        ['value' => 'industrie', 'label' => 'Industrie', 'is_active' => false],
    ]);

    expect($normalizer->normalize($definition, 'btp'))
        ->toBe(['column' => 'value_text', 'value' => 'btp'])
        ->and($normalizer->normalize($definition, 'industrie', 'industrie'))
        ->toBe(['column' => 'value_text', 'value' => 'industrie']);

    expect(fn () => $normalizer->normalize($definition, 'industrie'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, 'industrie', 'btp'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, 'inconnue'))->toThrow(ValidationException::class);
});

it('normalise et valide les URL HTTP et HTTPS', function (): void {
    $normalizer = new ClientCustomFieldValueNormalizer;
    $definition = customFieldNormalizerDefinition('url');

    expect($normalizer->normalize($definition, 'https://example.test/page?q=1'))
        ->toBe(['column' => 'value_text', 'value' => 'https://example.test/page?q=1'])
        ->and($normalizer->normalize($definition, 'http://example.test'))
        ->toBe(['column' => 'value_text', 'value' => 'http://example.test']);

    expect(fn () => $normalizer->normalize($definition, 'example.test'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, 'ftp://example.test'))->toThrow(ValidationException::class)
        ->and(fn () => $normalizer->normalize($definition, 'javascript:alert(1)'))->toThrow(ValidationException::class);
});
