<?php

use App\Domains\Documents\Actions\UpdateDocumentAlertSettings;
use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\DocumentAlertRule;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Domains\Documents\Services\DocumentAlertRecipientDirectory;
use App\Domains\Documents\Services\DocumentAlertSettingsReader;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function documentAlertActor(string $role = 'DIR'): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/**
 * @param  array<int, DocumentAlertRuleData>|null  $beforeRules
 * @param  array<int, int>|null  $recipientIds
 */
function documentAlertSettings(
    ?array $beforeRules = null,
    ?array $recipientIds = null,
    bool $isEnabled = true,
    bool $inApp = true,
    bool $email = true,
    bool $onExpiration = true,
    bool $afterExpiration = true,
): DocumentAlertSettingsData {
    return new DocumentAlertSettingsData(
        isEnabled: $isEnabled,
        inAppNotificationsEnabled: $inApp,
        emailNotificationsEnabled: $email,
        beforeExpirationRules: $beforeRules ?? [
            new DocumentAlertRuleData(30, true),
            new DocumentAlertRuleData(15, true),
            new DocumentAlertRuleData(7, true),
        ],
        onExpirationEnabled: $onExpiration,
        afterExpirationEnabled: $afterExpiration,
        recipientIds: $recipientIds ?? [],
    );
}

it('retourne une configuration par défaut tant qu’aucun instantané n’existe', function (): void {
    $settings = app(DocumentAlertSettingsReader::class)->read(documentAlertActor());

    expect($settings->isEnabled)->toBeTrue()
        ->and($settings->inAppNotificationsEnabled)->toBeTrue()
        ->and($settings->emailNotificationsEnabled)->toBeTrue()
        ->and($settings->onExpirationEnabled)->toBeTrue()
        ->and($settings->afterExpirationEnabled)->toBeTrue()
        ->and(array_map(static fn (DocumentAlertRuleData $rule): int => $rule->daysBefore, $settings->beforeExpirationRules))
        ->toBe([30, 15, 7])
        ->and($settings->recipientIds)->toBe([]);
});

it('enregistre la configuration globale, ses règles et ses destinataires', function (): void {
    $actor = documentAlertActor();
    $firstRecipient = User::factory()->create();
    $secondRecipient = User::factory()->create();

    $setting = app(UpdateDocumentAlertSettings::class)->handle(
        $actor,
        documentAlertSettings(
            beforeRules: [
                new DocumentAlertRuleData(45, true),
                new DocumentAlertRuleData(15, false),
                new DocumentAlertRuleData(3, true),
            ],
            recipientIds: [$firstRecipient->id, $secondRecipient->id],
            isEnabled: false,
            inApp: true,
            email: false,
            onExpiration: false,
            afterExpiration: true,
        ),
    );

    expect($setting->category_id)->toBeNull()
        ->and($setting->effective_from->toDateString())->toBe('2026-12-17')
        ->and($setting->is_enabled)->toBeFalse()
        ->and($setting->in_app_notifications_enabled)->toBeTrue()
        ->and($setting->email_notifications_enabled)->toBeFalse();

    $rules = DocumentAlertRule::query()
        ->where('document_alert_setting_id', $setting->id)
        ->orderBy('alert_type')
        ->orderBy('slot')
        ->get()
        ->keyBy(static fn (DocumentAlertRule $rule): string => $rule->alert_type->value.'|'.$rule->slot);

    expect($rules)->toHaveCount(5)
        ->and($rules[DocumentAlertType::BeforeExpiration->value.'|1']->days_before)->toBe(45)
        ->and($rules[DocumentAlertType::BeforeExpiration->value.'|2']->days_before)->toBe(15)
        ->and($rules[DocumentAlertType::BeforeExpiration->value.'|2']->is_enabled)->toBeFalse()
        ->and($rules[DocumentAlertType::BeforeExpiration->value.'|3']->days_before)->toBe(3)
        ->and($rules[DocumentAlertType::OnExpiration->value.'|1']->is_enabled)->toBeFalse()
        ->and($rules[DocumentAlertType::AfterExpiration->value.'|1']->is_enabled)->toBeTrue();

    expect(DB::table('document_alert_recipients')->where('document_alert_setting_id', $setting->id)->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$firstRecipient->id, $secondRecipient->id])->sort()->values()->all());

    $read = app(DocumentAlertSettingsReader::class)->read($actor);

    expect($read->isEnabled)->toBeFalse()
        ->and($read->emailNotificationsEnabled)->toBeFalse()
        ->and($read->onExpirationEnabled)->toBeFalse()
        ->and(array_map(static fn (DocumentAlertRuleData $rule): int => $rule->daysBefore, $read->beforeExpirationRules))
        ->toBe([45, 15, 3])
        ->and($read->beforeExpirationRules[1]->isEnabled)->toBeFalse()
        ->and($read->recipientIds)->toBe([$firstRecipient->id, $secondRecipient->id]);
});

it('refuse les acteurs sans permission pour lire, lister ou modifier', function (): void {
    $actor = documentAlertActor('ADM');
    $recipient = User::factory()->create();

    expect(fn () => app(DocumentAlertSettingsReader::class)->read($actor))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(DocumentAlertRecipientDirectory::class)->options($actor))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateDocumentAlertSettings::class)->handle($actor, documentAlertSettings(recipientIds: [$recipient->id])))
        ->toThrow(AuthorizationException::class);

    expect(DocumentAlertSetting::query()->count())->toBe(0);
});

it('autorise SA à enregistrer la configuration', function (): void {
    app(UpdateDocumentAlertSettings::class)->handle(documentAlertActor('SA'), documentAlertSettings());

    expect(DocumentAlertSetting::query()->count())->toBe(1);
});

it('propose uniquement les utilisateurs actifs comme destinataires', function (): void {
    $actor = documentAlertActor();
    $active = User::factory()->create(['name' => 'Alice Active']);
    $inactive = User::factory()->unverified()->create(['name' => 'Bob Inactif']);

    $options = app(DocumentAlertRecipientDirectory::class)->options($actor);

    expect($options)->toHaveKey($active->id)
        ->and($options)->not->toHaveKey($inactive->id)
        ->and($options[$active->id])->toContain('Alice Active')
        ->and($options[$active->id])->toContain($active->email);
});

it('refuse un destinataire inactif ou introuvable sans créer d’instantané', function (): void {
    $actor = documentAlertActor();
    $inactive = User::factory()->unverified()->create();

    foreach ([[$inactive->id], [999999]] as $recipientIds) {
        try {
            app(UpdateDocumentAlertSettings::class)->handle($actor, documentAlertSettings(recipientIds: $recipientIds));
            throw new RuntimeException('ValidationException attendue pour les destinataires.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('recipient_ids');
        }
    }

    expect(DocumentAlertSetting::query()->count())->toBe(0);
});

it('déduplique les destinataires valides', function (): void {
    $actor = documentAlertActor();
    $recipient = User::factory()->create();

    $setting = app(UpdateDocumentAlertSettings::class)->handle(
        $actor,
        documentAlertSettings(recipientIds: [$recipient->id, $recipient->id]),
    );

    expect(DB::table('document_alert_recipients')->where('document_alert_setting_id', $setting->id)->count())->toBe(1);
});

it('accepte un ordre strictement décroissant aux bornes de 1 et 365 jours', function (): void {
    $actor = documentAlertActor();

    $setting = app(UpdateDocumentAlertSettings::class)->handle(
        $actor,
        documentAlertSettings(beforeRules: [
            new DocumentAlertRuleData(365, false),
            new DocumentAlertRuleData(180, true),
            new DocumentAlertRuleData(1, true),
        ]),
    );

    $rules = DocumentAlertRule::query()
        ->where('document_alert_setting_id', $setting->id)
        ->where('alert_type', DocumentAlertType::BeforeExpiration)
        ->orderBy('slot')
        ->get();

    expect($rules->pluck('days_before')->all())->toBe([365, 180, 1])
        ->and($rules->pluck('is_enabled')->all())->toBe([false, true, true]);
});

it('refuse les délais invalides, dupliqués ou mal ordonnés', function (array $days, string $field): void {
    $rules = [];

    foreach ($days as $day) {
        $rules[] = new DocumentAlertRuleData($day, true);
    }

    try {
        app(UpdateDocumentAlertSettings::class)->handle(
            documentAlertActor(),
            documentAlertSettings(beforeRules: $rules),
        );
        throw new RuntimeException('ValidationException attendue pour les délais.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }

    expect(DocumentAlertSetting::query()->count())->toBe(0);
})->with([
    'délai nul' => [[0, 15, 7], 'before_1_days'],
    'délai négatif' => [[30, -1, 7], 'before_2_days'],
    'délai supérieur à un an' => [[30, 15, 366], 'before_3_days'],
    'délais dupliqués sur les deux premiers' => [[30, 30, 7], 'before_2_days'],
    'délais dupliqués sur les deux derniers' => [[30, 15, 15], 'before_3_days'],
    'ordre croissant' => [[7, 15, 30], 'before_2_days'],
    'ordre non monotone' => [[30, 5, 10], 'before_3_days'],
    'ordre non monotone avec premier seuil trop bas' => [[3, 30, 15], 'before_2_days'],
]);

it('crée un instantané par date et conserve les paramètres antérieurs', function (): void {
    $actor = documentAlertActor();
    $firstDayRecipient = User::factory()->create();
    $secondDayRecipient = User::factory()->create();

    app(UpdateDocumentAlertSettings::class)->handle(
        $actor,
        documentAlertSettings(
            beforeRules: [
                new DocumentAlertRuleData(30, true),
                new DocumentAlertRuleData(15, true),
                new DocumentAlertRuleData(7, true),
            ],
            recipientIds: [$firstDayRecipient->id],
            isEnabled: true,
        ),
    );

    Carbon::setTestNow(Carbon::parse('2026-12-18 09:00:00', 'UTC'));

    app(UpdateDocumentAlertSettings::class)->handle(
        $actor,
        documentAlertSettings(
            beforeRules: [
                new DocumentAlertRuleData(60, true),
                new DocumentAlertRuleData(20, false),
                new DocumentAlertRuleData(5, false),
            ],
            recipientIds: [$secondDayRecipient->id],
            isEnabled: false,
        ),
    );

    expect(DocumentAlertSetting::query()->count())->toBe(2)
        ->and(DocumentAlertSetting::query()->orderBy('effective_from')->pluck('effective_from')->map->toDateString()->all())
        ->toBe(['2026-12-17', '2026-12-18']);

    $reader = app(DocumentAlertSettingsReader::class);
    $firstDay = $reader->forDate(CarbonImmutable::parse('2026-12-17'));
    $secondDay = $reader->forDate(CarbonImmutable::parse('2026-12-18'));
    $beforeAnyConfiguration = $reader->forDate(CarbonImmutable::parse('2026-12-16'));

    expect($firstDay->isEnabled)->toBeTrue()
        ->and(array_map(static fn (DocumentAlertRuleData $rule): int => $rule->daysBefore, $firstDay->beforeExpirationRules))
        ->toBe([30, 15, 7])
        ->and($firstDay->recipientIds)->toBe([$firstDayRecipient->id])
        ->and($secondDay->isEnabled)->toBeFalse()
        ->and(array_map(static fn (DocumentAlertRuleData $rule): int => $rule->daysBefore, $secondDay->beforeExpirationRules))
        ->toBe([60, 20, 5])
        ->and($secondDay->beforeExpirationRules[1]->isEnabled)->toBeFalse()
        ->and($secondDay->recipientIds)->toBe([$secondDayRecipient->id])
        ->and($beforeAnyConfiguration->isEnabled)->toBeTrue()
        ->and($beforeAnyConfiguration->recipientIds)->toBe([]);
});

it('met à jour l’instantané du jour sans créer de doublon le même jour', function (): void {
    $actor = documentAlertActor();
    $recipient = User::factory()->create();
    $update = app(UpdateDocumentAlertSettings::class);

    $first = $update->handle($actor, documentAlertSettings(recipientIds: [$recipient->id]));
    $second = $update->handle($actor, documentAlertSettings(
        beforeRules: [
            new DocumentAlertRuleData(45, false),
            new DocumentAlertRuleData(12, true),
            new DocumentAlertRuleData(4, true),
        ],
        recipientIds: [],
        email: false,
    ));

    expect($first->id)->toBe($second->id)
        ->and(DocumentAlertSetting::query()->count())->toBe(1)
        ->and(DocumentAlertRule::query()->where('document_alert_setting_id', $second->id)->count())->toBe(5)
        ->and(DB::table('document_alert_recipients')->where('document_alert_setting_id', $second->id)->count())->toBe(0)
        ->and($second->email_notifications_enabled)->toBeFalse();

    $read = app(DocumentAlertSettingsReader::class)->read($actor);

    expect(array_map(static fn (DocumentAlertRuleData $rule): int => $rule->daysBefore, $read->beforeExpirationRules))
        ->toBe([45, 12, 4])
        ->and($read->beforeExpirationRules[0]->isEnabled)->toBeFalse()
        ->and($read->recipientIds)->toBe([]);
});
