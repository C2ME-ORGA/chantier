<?php

use App\Domains\Clients\Data\ClientCustomFieldOption;

it('sérialise et désérialise une option de liste', function (): void {
    $option = ClientCustomFieldOption::fromArray([
        'value' => 'btp',
        'label' => 'BTP',
        'is_active' => false,
    ]);

    expect($option->value)->toBe('btp')
        ->and($option->label)->toBe('BTP')
        ->and($option->isActive)->toBeFalse()
        ->and($option->toArray())->toBe([
            'value' => 'btp',
            'label' => 'BTP',
            'is_active' => false,
        ]);
});

it('active une option par défaut lorsque le drapeau est absent', function (): void {
    $option = ClientCustomFieldOption::fromArray([
        'value' => 'industrie',
        'label' => 'Industrie',
    ]);

    expect($option->isActive)->toBeTrue()
        ->and($option->toArray()['is_active'])->toBeTrue();
});

it('refuse une option incomplète ou mal typée', function (): void {
    expect(fn () => ClientCustomFieldOption::fromArray(['value' => 'btp']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => ClientCustomFieldOption::fromArray([
            'value' => 'btp',
            'label' => 'BTP',
            'is_active' => 'non',
        ]))->toThrow(InvalidArgumentException::class);
});
