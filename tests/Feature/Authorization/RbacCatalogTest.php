<?php

use App\Domains\Identity\Catalog\PermissionCatalog;
use App\Domains\Identity\Catalog\RoleCatalog;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Filament\Panel;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->seed(RbacCatalogSeeder::class);
});

test('le catalogue crée les huit rôles avec le guard web', function () {
    expect(Role::query()->where('guard_name', 'web')->count())
        ->toBe(count(RoleCatalog::all()));

    foreach (array_keys(RoleCatalog::all()) as $roleName) {
        expect(Role::query()
            ->where('name', $roleName)
            ->where('guard_name', 'web')
            ->exists())->toBeTrue();
    }
});

test('le catalogue crée uniquement les permissions définies', function () {
    expect(Permission::query()->where('guard_name', 'web')->count())
        ->toBe(count(PermissionCatalog::all()));

    expect(Permission::query()
        ->where('name', 'identity.admin_panel.access')
        ->where('guard_name', 'web')
        ->exists())->toBeTrue();

    expect(Permission::query()
        ->where('name', 'clients.factures_clients.issue')
        ->exists())->toBeTrue();
});

test('les associations de rôles suivent le catalogue explicite', function () {
    $direction = Role::findByName('DIR', 'web');
    $administratif = Role::findByName('ADM', 'web');
    $gestionnaire = Role::findByName('GAF', 'web');
    $salarie = Role::findByName('SAL', 'web');

    expect($direction->hasPermissionTo('clients.reglements.validate'))->toBeTrue()
        ->and($administratif->hasPermissionTo('clients.reglements.validate'))->toBeFalse()
        ->and($gestionnaire->hasPermissionTo('clients.factures_clients.issue'))->toBeTrue()
        ->and($salarie->hasPermissionTo('identity.admin_panel.access'))->toBeFalse();
});

test('les permissions CHAN-52 sont attribuées sans nouveau droit SA', function () {
    $expectedAssignments = [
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

    foreach ($expectedAssignments as $permission => $roles) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe($roles);

        foreach (array_keys(RoleCatalog::all()) as $roleName) {
            $role = Role::findByName($roleName, 'web');

            expect($role->hasPermissionTo($permission))->toBe(in_array($roleName, $roles, true));
        }
    }
});

test('les permissions CHAN-103 interactions sont attribuées à DIR et ADM', function () {
    $expectedAssignments = [
        'clients.interactions.view' => ['DIR', 'ADM'],
        'clients.interactions.create' => ['DIR', 'ADM'],
    ];

    foreach ($expectedAssignments as $permission => $roles) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe($roles)
            ->and(Permission::query()
                ->where('name', $permission)
                ->where('guard_name', 'web')
                ->exists())->toBeTrue();

        foreach (array_keys(RoleCatalog::all()) as $roleName) {
            $role = Role::findByName($roleName, 'web');

            expect($role->hasPermissionTo($permission))->toBe(in_array($roleName, $roles, true));
        }
    }

    expect(PermissionCatalog::all()['clients.contacts.view'])->toBe(['DIR', 'ADM'])
        ->and(PermissionCatalog::all()['clients.contacts.create'])->toBe(['DIR', 'ADM']);
});

test('les permissions CHAN-100 séparent la gestion des définitions et la modification des valeurs', function () {
    $expectedAssignments = [
        'clients.champs_personnalises.manage' => ['DIR', 'SA'],
        'clients.champs_personnalises.update' => ['DIR', 'ADM'],
    ];

    foreach ($expectedAssignments as $permission => $roles) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe($roles);

        foreach (array_keys(RoleCatalog::all()) as $roleName) {
            $role = Role::findByName($roleName, 'web');

            expect($role->hasPermissionTo($permission))->toBe(in_array($roleName, $roles, true));
        }
    }

    expect(PermissionCatalog::all())->toHaveKey('clients.clients.view')
        ->and(PermissionCatalog::all()['clients.clients.view'])->toBe(['DIR', 'ADM'])
        ->and(PermissionCatalog::all())->not->toHaveKey('clients.champs_personnalises.view');
});

test('un utilisateur cumulant plusieurs rôles hérite de l’union des permissions CHAN-100', function () {
    $user = User::factory()->create();
    $user->assignRole('ADM', 'SA');

    expect($user->can('clients.champs_personnalises.manage'))->toBeTrue()
        ->and($user->can('clients.champs_personnalises.update'))->toBeTrue();
});

test('les permissions CHAN-102 Documents sont attribuées exclusivement à DIR', function () {
    $expectedAssignments = [
        'documents.documents.create' => ['DIR'],
        'documents.versions.create' => ['DIR'],
    ];

    foreach ($expectedAssignments as $permission => $assignedRoles) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe($assignedRoles)
            ->and(Permission::query()
                ->where('name', $permission)
                ->where('guard_name', 'web')
                ->exists())->toBeTrue();

        foreach (array_keys(RoleCatalog::all()) as $roleName) {
            $role = Role::findByName($roleName, 'web');

            expect($role->hasPermissionTo($permission))->toBe(in_array($roleName, $assignedRoles, true));
        }
    }
});

test('les permissions CHAN-102 L1-06.1 Documents sont attribuées exclusivement à DIR', function () {
    $expectedAssignments = [
        'documents.documents.view' => ['DIR'],
        'documents.versions.view' => ['DIR'],
        'documents.versions.download' => ['DIR'],
    ];

    foreach ($expectedAssignments as $permission => $assignedRoles) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe($assignedRoles)
            ->and(Permission::query()
                ->where('name', $permission)
                ->where('guard_name', 'web')
                ->exists())->toBeTrue();

        foreach (array_keys(RoleCatalog::all()) as $roleName) {
            $role = Role::findByName($roleName, 'web');

            expect($role->hasPermissionTo($permission))->toBe(in_array($roleName, $assignedRoles, true));
        }
    }

    $documentsPermissions = collect(PermissionCatalog::all())
        ->keys()
        ->filter(fn (string $permission): bool => str_starts_with($permission, 'documents.'))
        ->values()
        ->all();

    expect($documentsPermissions)->toBe([
        'documents.documents.create',
        'documents.versions.create',
        'documents.categories.manage',
        'documents.alerts.manage',
        'documents.documents.view',
        'documents.versions.view',
        'documents.versions.download',
    ]);
});

test('les permissions CHAN-102 de gestion des catégories documentaires sont réservées à DIR et SA', function () {
    $expectedAssignments = [
        'documents.categories.manage' => ['DIR', 'SA'],
    ];

    foreach ($expectedAssignments as $permission => $assignedRoles) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe($assignedRoles)
            ->and(Permission::query()
                ->where('name', $permission)
                ->where('guard_name', 'web')
                ->exists())->toBeTrue();

        foreach (array_keys(RoleCatalog::all()) as $roleName) {
            $role = Role::findByName($roleName, 'web');

            expect($role->hasPermissionTo($permission))->toBe(in_array($roleName, $assignedRoles, true));
        }
    }
});

test('la permission CHAN-102 de configuration des alertes documentaires est réservée à DIR et SA', function () {
    $expectedAssignments = [
        'documents.alerts.manage' => ['DIR', 'SA'],
    ];

    foreach ($expectedAssignments as $permission => $assignedRoles) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe($assignedRoles)
            ->and(Permission::query()
                ->where('name', $permission)
                ->where('guard_name', 'web')
                ->exists())->toBeTrue();

        foreach (array_keys(RoleCatalog::all()) as $roleName) {
            $role = Role::findByName($roleName, 'web');

            expect($role->hasPermissionTo($permission))->toBe(in_array($roleName, $assignedRoles, true));
        }
    }
});

test('le seeder est réexécutable sans créer de doublons', function () {
    $expectedRoles = count(RoleCatalog::all());
    $expectedPermissions = count(PermissionCatalog::all());

    $this->seed(RbacCatalogSeeder::class);
    $this->seed(RbacCatalogSeeder::class);

    expect(Role::query()->where('guard_name', 'web')->count())->toBe($expectedRoles)
        ->and(Permission::query()->where('guard_name', 'web')->count())->toBe($expectedPermissions);
});

test('aucun rôle n’est attribué automatiquement à un utilisateur existant', function () {
    $user = User::factory()->create();

    expect($user->roles)->toBeEmpty();
});

test('le panel est réservé aux rôles disposant de la permission dédiée', function () {
    $panel = Mockery::mock(Panel::class);

    $administratif = User::factory()->create();
    $administratif->assignRole('ADM');

    $salarie = User::factory()->create();
    $salarie->assignRole('SAL');

    $sansRole = User::factory()->create();

    expect($administratif->canAccessPanel($panel))->toBeTrue()
        ->and($salarie->canAccessPanel($panel))->toBeFalse()
        ->and($sansRole->canAccessPanel($panel))->toBeFalse();
});

test('le catalogue respecte les conventions atomiques et la règle DIR', function () {
    $roleNames = array_keys(RoleCatalog::all());
    $sensitivePermissions = [
        'identity.security_events.view',
        'identity.devices.manage',
    ];

    foreach (PermissionCatalog::all() as $permission => $assignedRoles) {
        expect($permission)->toMatch('/^[a-z_]+\.[a-z_]+\.[a-z_]+$/');

        foreach ($assignedRoles as $roleName) {
            expect($roleNames)->toContain($roleName);
        }

        if ($permission === 'identity.admin_panel.access' || in_array($permission, $sensitivePermissions, true)) {
            continue;
        }

        expect($assignedRoles)->not->toBeEmpty()
            ->and($assignedRoles)->toContain('DIR');
    }

    foreach ($sensitivePermissions as $permission) {
        expect(PermissionCatalog::all())->toHaveKey($permission)
            ->and(PermissionCatalog::all()[$permission])->toBe(['SA', 'DIR']);
    }

    expect(array_keys(PermissionCatalog::all()))
        ->not->toContain('accounting.journals.view')
        ->not->toContain('bank_payments.execute');
});

test('chaque rôle possède exactement les permissions définies dans le catalogue', function () {
    foreach (RoleCatalog::all() as $roleName => $label) {
        $role = Role::findByName($roleName, 'web');

        $expected = collect(PermissionCatalog::all())
            ->filter(fn (array $assignedRoles) => in_array($roleName, $assignedRoles, true))
            ->keys()
            ->sort()
            ->values()
            ->all();

        $actual = $role->permissions()
            ->pluck('name')
            ->sort()
            ->values()
            ->all();

        expect($actual)->toBe($expected, "Permissions inattendues pour le rôle {$roleName} ({$label}).");
    }
});
test('Sanctum authentifie un utilisateur et conserve la résolution des permissions Spatie web', function () {
    $user = User::factory()->create();
    $user->assignRole('DIR');

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/user');

    $response->assertOk()
        ->assertJsonPath('id', $user->id);

    expect(auth('sanctum')->user()->can('clients.reglements.validate'))->toBeTrue();
});

test('la synchronisation remplace les permissions des rôles gérés sans toucher aux autres attributions', function () {
    $permissionManuelle = Permission::findOrCreate('legacy.manual.permission', 'web');

    $administratif = Role::findByName('ADM', 'web');
    $administratif->givePermissionTo($permissionManuelle);

    $roleExterne = Role::create([
        'name' => 'EXTERNAL',
        'guard_name' => 'web',
    ]);
    $roleExterne->givePermissionTo($permissionManuelle);

    $utilisateur = User::factory()->create();
    $utilisateur->givePermissionTo($permissionManuelle);

    $this->seed(RbacCatalogSeeder::class);

    expect(Permission::query()
        ->where('name', 'legacy.manual.permission')
        ->where('guard_name', 'web')
        ->exists())->toBeTrue()
        ->and($administratif->fresh()->hasPermissionTo($permissionManuelle))->toBeFalse()
        ->and($roleExterne->fresh()->hasPermissionTo($permissionManuelle))->toBeTrue()
        ->and($utilisateur->fresh()->hasPermissionTo($permissionManuelle))->toBeTrue();
});

test('tous les rôles et permissions du référentiel utilisent exclusivement le guard web', function () {
    expect(Role::query()->pluck('guard_name')->unique()->all())->toBe(['web'])
        ->and(Permission::query()->pluck('guard_name')->unique()->all())->toBe(['web'])
        ->and(Role::query()->pluck('name')->sort()->values()->all())
        ->toBe(collect(array_keys(RoleCatalog::all()))->sort()->values()->all())
        ->and(Permission::query()->pluck('name')->sort()->values()->all())
        ->toBe(collect(array_keys(PermissionCatalog::all()))->sort()->values()->all());
});

test('la matrice complète des rôles détermine l’accès au panel Filament', function () {
    $panel = Mockery::mock(Panel::class);
    $panelRoles = PermissionCatalog::all()['identity.admin_panel.access'];

    foreach (RoleCatalog::all() as $roleName => $label) {
        $user = User::factory()->create();
        $user->assignRole($roleName);

        expect($user->canAccessPanel($panel))
            ->toBe(in_array($roleName, $panelRoles, true), "Accès panel incorrect pour {$roleName} ({$label}).");
    }
});

test('le seeder invalide un cache préchauffé et restaure la matrice RBAC', function () {
    $registrar = app(PermissionRegistrar::class);
    $registrar->forgetCachedPermissions();
    $registrar->getPermissions();

    expect(Cache::has(config('permission.cache.key')))->toBeTrue();

    $permission = Permission::findOrCreate('legacy.cached.permission', 'web');
    $administratif = Role::findByName('ADM', 'web');
    $administratif->givePermissionTo($permission);

    $this->seed(RbacCatalogSeeder::class);

    expect(Cache::has(config('permission.cache.key')))->toBeFalse()
        ->and($administratif->fresh()->hasPermissionTo('legacy.cached.permission'))->toBeFalse()
        ->and($administratif->fresh()->hasPermissionTo('clients.prospects.view'))->toBeTrue();
});
