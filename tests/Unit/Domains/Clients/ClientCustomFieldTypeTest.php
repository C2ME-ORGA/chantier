<?php

use App\Domains\Clients\Data\ClientCustomFieldType;

it('expose les huit types de champs personnalisés attendus', function (): void {
    expect(ClientCustomFieldType::cases())->toHaveCount(8)
        ->and(array_map(
            static fn (ClientCustomFieldType $type): string => $type->value,
            ClientCustomFieldType::cases(),
        ))->toBe([
            'text',
            'long_text',
            'integer',
            'decimal',
            'date',
            'boolean',
            'select',
            'url',
        ]);
});

it('associe chaque type à un libellé français', function (): void {
    expect(ClientCustomFieldType::Text->label())->toBe('Texte court')
        ->and(ClientCustomFieldType::LongText->label())->toBe('Texte long')
        ->and(ClientCustomFieldType::Integer->label())->toBe('Entier')
        ->and(ClientCustomFieldType::Decimal->label())->toBe('Décimal')
        ->and(ClientCustomFieldType::Date->label())->toBe('Date')
        ->and(ClientCustomFieldType::Boolean->label())->toBe('Booléen')
        ->and(ClientCustomFieldType::Select->label())->toBe('Liste de choix')
        ->and(ClientCustomFieldType::Url->label())->toBe('URL');
});

it('associe chaque type à sa colonne de stockage typée', function (): void {
    expect(ClientCustomFieldType::Text->valueColumn())->toBe('value_text')
        ->and(ClientCustomFieldType::LongText->valueColumn())->toBe('value_text')
        ->and(ClientCustomFieldType::Integer->valueColumn())->toBe('value_integer')
        ->and(ClientCustomFieldType::Decimal->valueColumn())->toBe('value_decimal')
        ->and(ClientCustomFieldType::Date->valueColumn())->toBe('value_date')
        ->and(ClientCustomFieldType::Boolean->valueColumn())->toBe('value_boolean')
        ->and(ClientCustomFieldType::Select->valueColumn())->toBe('value_text')
        ->and(ClientCustomFieldType::Url->valueColumn())->toBe('value_text');
});
