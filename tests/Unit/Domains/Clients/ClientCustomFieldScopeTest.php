<?php

use App\Domains\Clients\Data\ClientCustomFieldScope;

it('détermine les types de clients concernés par un périmètre', function (): void {
    expect(ClientCustomFieldScope::All->matches('company'))->toBeTrue()
        ->and(ClientCustomFieldScope::All->matches('individual'))->toBeTrue()
        ->and(ClientCustomFieldScope::Company->matches('company'))->toBeTrue()
        ->and(ClientCustomFieldScope::Company->matches('individual'))->toBeFalse()
        ->and(ClientCustomFieldScope::Individual->matches('individual'))->toBeTrue()
        ->and(ClientCustomFieldScope::Individual->matches('company'))->toBeFalse();
});

it('expose les libellés des périmètres', function (): void {
    expect(ClientCustomFieldScope::All->label())->toBe('Tous les clients')
        ->and(ClientCustomFieldScope::Company->label())->toBe('Entreprises')
        ->and(ClientCustomFieldScope::Individual->label())->toBe('Particuliers');
});
