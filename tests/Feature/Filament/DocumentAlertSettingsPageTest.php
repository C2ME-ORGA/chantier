<?php

use App\Domains\Documents\Models\DocumentAlertRule;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Filament\Pages\DocumentAlertSettingsPage;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RbacCatalogSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function documentAlertPageUser(string $role = 'DIR'): User
{
    $user = User::factory()->create();
    $user->assignRole($role);
    $user->saveAppAuthenticationSecret('test-totp-secret');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function documentAlertPagePayload(array $overrides = []): array
{
    return array_merge([
        'is_enabled' => true,
        'before_1_enabled' => true,
        'before_1_days' => 30,
        'before_2_enabled' => true,
        'before_2_days' => 15,
        'before_3_enabled' => true,
        'before_3_days' => 7,
        'on_expiration_enabled' => true,
        'after_expiration_enabled' => true,
        'in_app_notifications_enabled' => true,
        'email_notifications_enabled' => true,
        'recipient_ids' => [],
    ], $overrides);
}

it('autorise DIR et SA à accéder à la configuration des alertes documentaires', function (): void {
    foreach (['DIR', 'SA'] as $role) {
        $user = documentAlertPageUser($role);
        $this->actingAs($user);

        expect(DocumentAlertSettingsPage::canAccess())->toBeTrue();

        $this->get(DocumentAlertSettingsPage::getUrl())
            ->assertOk()
            ->assertSee('Alertes documentaires');
    }
});

it('refuse les autres rôles sur la configuration des alertes documentaires', function (): void {
    $user = documentAlertPageUser('ADM');
    $this->actingAs($user);

    expect(DocumentAlertSettingsPage::canAccess())->toBeFalse();

    $this->get('/admin')
        ->assertOk()
        ->assertDontSee('Alertes documentaires');

    $this->get(DocumentAlertSettingsPage::getUrl())
        ->assertForbidden();

    Livewire::actingAs($user)
        ->test(DocumentAlertSettingsPage::class)
        ->assertForbidden();
});

it('affiche la configuration courante avec les valeurs par défaut', function (): void {
    Livewire::actingAs(documentAlertPageUser())
        ->test(DocumentAlertSettingsPage::class)
        ->assertSchemaStateSet([
            'is_enabled' => true,
            'before_1_enabled' => true,
            'before_1_days' => 30,
            'before_2_enabled' => true,
            'before_2_days' => 15,
            'before_3_enabled' => true,
            'before_3_days' => 7,
            'on_expiration_enabled' => true,
            'after_expiration_enabled' => true,
            'in_app_notifications_enabled' => true,
            'email_notifications_enabled' => true,
            'recipient_ids' => [],
        ]);
});

it('enregistre la configuration et les destinataires depuis l’administration', function (): void {
    $actor = documentAlertPageUser();
    $firstRecipient = User::factory()->create();
    $secondRecipient = User::factory()->create();

    Livewire::actingAs($actor)
        ->test(DocumentAlertSettingsPage::class)
        ->fillForm(documentAlertPagePayload([
            'is_enabled' => false,
            'before_1_enabled' => false,
            'before_1_days' => 45,
            'before_2_days' => 20,
            'before_3_days' => 5,
            'on_expiration_enabled' => false,
            'after_expiration_enabled' => false,
            'in_app_notifications_enabled' => false,
            'email_notifications_enabled' => true,
            'recipient_ids' => [$firstRecipient->id, $secondRecipient->id],
        ]))
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Paramètres des alertes documentaires enregistrés');

    $setting = DocumentAlertSetting::query()->sole();

    expect($setting->is_enabled)->toBeFalse()
        ->and($setting->in_app_notifications_enabled)->toBeFalse()
        ->and($setting->email_notifications_enabled)->toBeTrue()
        ->and($setting->effective_from->toDateString())->toBe('2026-12-17')
        ->and(DocumentAlertRule::query()->where('document_alert_setting_id', $setting->id)->count())->toBe(5)
        ->and($setting->recipients()->pluck('users.id')->sort()->values()->all())
        ->toBe(collect([$firstRecipient->id, $secondRecipient->id])->sort()->values()->all());
});

it('valide les délais saisis dans le formulaire', function (array $overrides, string $field): void {
    Livewire::actingAs(documentAlertPageUser())
        ->test(DocumentAlertSettingsPage::class)
        ->fillForm(documentAlertPagePayload($overrides))
        ->call('save')
        ->assertHasFormErrors([$field])
        ->assertNotNotified();

    expect(DocumentAlertSetting::query()->count())->toBe(0);
})->with([
    'délai nul' => [['before_1_days' => 0], 'before_1_days'],
    'délai trop élevé' => [['before_2_days' => 366], 'before_2_days'],
    'délai dupliqué' => [['before_2_days' => 30], 'before_2_days'],
    'ordre croissant' => [['before_1_days' => 7, 'before_2_days' => 30, 'before_3_days' => 15], 'before_2_days'],
    'ordre non monotone' => [['before_1_days' => 30, 'before_2_days' => 5, 'before_3_days' => 10], 'before_3_days'],
]);

it('refuse un destinataire inactif soumis depuis le formulaire', function (): void {
    $inactive = User::factory()->unverified()->create();

    Livewire::actingAs(documentAlertPageUser())
        ->test(DocumentAlertSettingsPage::class)
        ->fillForm(documentAlertPagePayload(['recipient_ids' => [$inactive->id]]))
        ->call('save')
        ->assertHasFormErrors(['recipient_ids.0'])
        ->assertNotNotified();

    expect(DocumentAlertSetting::query()->count())->toBe(0);
});

it('refuse l’enregistrement si la permission est révoquée après le montage', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo('identity.admin_panel.access', 'documents.alerts.manage');
    $user->saveAppAuthenticationSecret('test-totp-secret');

    $component = Livewire::actingAs($user)
        ->test(DocumentAlertSettingsPage::class);

    $user->revokePermissionTo('documents.alerts.manage');

    $component
        ->call('save')
        ->assertForbidden();

    expect(DocumentAlertSetting::query()->count())->toBe(0);
});
