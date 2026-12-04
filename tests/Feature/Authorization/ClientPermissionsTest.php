<?php

use App\Domains\Identity\Catalog\PermissionCatalog;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function clientChan52Permissions(): array
{
    return [
        'clients.archives.view' => ['DIR', 'ADM'],
        'clients.clients.archive' => ['DIR'],
        'clients.clients.restore' => ['DIR'],
        'clients.clients.merge' => ['DIR'],
        'clients.contacts.archive' => ['DIR'],
        'clients.contacts.restore' => ['DIR'],
        'clients.doublons.view' => ['DIR', 'ADM'],
        'clients.doublons.detect' => ['DIR', 'ADM'],
        'clients.doublons.dismiss' => ['DIR'],
    ];
}

test('le catalogue contient les permissions CHAN-52 avec les rôles attendus', function (): void {
    $catalog = PermissionCatalog::all();

    foreach (clientChan52Permissions() as $permission => $roles) {
        expect($catalog)->toHaveKey($permission)
            ->and($catalog[$permission])->toBe($roles);
    }
});

test('les permissions CHAN-52 sont attribuées à DIR et ADM selon la décision métier', function (): void {
    $direction = Role::findByName('DIR', 'web');
    $administratif = Role::findByName('ADM', 'web');

    foreach (array_keys(clientChan52Permissions()) as $permission) {
        expect($direction->hasPermissionTo($permission))->toBeTrue();
    }

    foreach (['clients.archives.view', 'clients.doublons.view', 'clients.doublons.detect'] as $permission) {
        expect($administratif->hasPermissionTo($permission))->toBeTrue();
    }

    foreach (['clients.clients.archive', 'clients.clients.restore', 'clients.clients.merge', 'clients.contacts.archive', 'clients.contacts.restore', 'clients.doublons.dismiss'] as $permission) {
        expect($administratif->hasPermissionTo($permission))->toBeFalse();
    }
});

test('aucune permission CHAN-52 n’est attribuée implicitement à SA', function (): void {
    $superAdmin = Role::findByName('SA', 'web');
    $user = User::factory()->create();
    $user->assignRole('SA');

    foreach (array_keys(clientChan52Permissions()) as $permission) {
        expect($superAdmin->hasPermissionTo($permission))->toBeFalse()
            ->and($user->can($permission))->toBeFalse();
    }
});
