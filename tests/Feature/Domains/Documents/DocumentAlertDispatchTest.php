<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\SendDueDocumentAlerts;
use App\Domains\Documents\Actions\UpdateDocumentAlertSettings;
use App\Domains\Documents\Data\DocumentAlertCandidate;
use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Data\DocumentAlertLeasePolicy;
use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertRunSummary;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentAlertEmission;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DocumentAlertEmissionRegistry;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function chan102AlertRecipient(string $name = 'Destinataire DIR'): User
{
    $user = User::factory()->create(['name' => $name]);
    $user->assignRole('DIR');

    return $user;
}

function chan102AlertSettings(
    User $actor,
    array $recipientIds,
    bool $isEnabled = true,
    bool $inApp = true,
    bool $email = true,
    ?array $beforeRules = null,
    bool $onExpiration = true,
    bool $afterExpiration = true,
): DocumentAlertSetting {
    return app(UpdateDocumentAlertSettings::class)->handle(
        $actor,
        new DocumentAlertSettingsData(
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
            recipientIds: $recipientIds,
        ),
    );
}

function chan102AlertClient(string $legalName = 'Bâtir Ouest Construction'): Client
{
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => $legalName]);

    return $client;
}

function chan102AlertCategory(): DocumentCategory
{
    return DocumentCategory::query()->firstOrCreate(
        ['code' => 'contrat'],
        [
            'name' => 'Contrat',
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ],
    );
}

/**
 * @return array{document: Document, version: DocumentVersion, client: Client}
 */
function chan102AlertDocument(
    ?string $expiresAt,
    string $title = 'Contrat de travaux',
    string $status = 'active',
    ?Client $client = null,
): array {
    $client ??= chan102AlertClient();
    $document = Document::factory()
        ->forClient($client->id)
        ->forCategory(chan102AlertCategory())
        ->create([
            'title' => $title,
            'status' => $status,
        ]);
    $version = DocumentVersion::factory()
        ->forDocument($document)
        ->create([
            'version_number' => 1,
            'expires_at' => $expiresAt,
        ]);

    return ['document' => $document, 'version' => $version, 'client' => $client];
}

function chan102AlertRun(?string $date = null): DocumentAlertRunSummary
{
    return app(SendDueDocumentAlerts::class)->handle(
        $date !== null ? Carbon::parse($date, 'UTC') : null,
    );
}

it('détecte et envoie l’alerte avant expiration au seuil configuré', function (int $days): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    $target = chan102AlertDocument(Carbon::parse('2027-01-01')->addDays($days)->toDateString());

    $summary = chan102AlertRun();

    $emission = DocumentAlertEmission::query()->sole();

    expect($summary->examinedDocuments)->toBe(1)
        ->and($summary->detectedAlerts)->toBe(1)
        ->and($summary->sentAlerts)->toBe(1)
        ->and($emission->document_id)->toBe($target['document']->id)
        ->and($emission->document_version_id)->toBe($target['version']->id)
        ->and($emission->alert_type)->toBe(DocumentAlertType::BeforeExpiration)
        ->and($emission->days_before)->toBe($days)
        ->and($emission->expires_at->toDateString())->toBe($target['version']->expires_at?->toDateString())
        ->and($emission->channel)->toBe(DocumentAlertChannel::InApp)
        ->and($emission->status)->toBe(DocumentAlertEmissionStatus::Sent)
        ->and($emission->attempts)->toBe(1)
        ->and($emission->sent_at)->not->toBeNull()
        ->and($director->notifications()->count())->toBe(1);
})->with([30, 15, 7]);

it('détecte l’alerte le jour de l’expiration', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    $target = chan102AlertDocument('2027-01-01');

    $summary = chan102AlertRun();
    $emission = DocumentAlertEmission::query()->sole();

    expect($summary->sentAlerts)->toBe(1)
        ->and($emission->alert_type)->toBe(DocumentAlertType::OnExpiration)
        ->and($emission->days_before)->toBe(0)
        ->and($emission->status)->toBe(DocumentAlertEmissionStatus::Sent);
});

it('détecte l’alerte après expiration à partir du lendemain et ne la répète pas', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    chan102AlertDocument('2026-12-31');

    $first = chan102AlertRun();
    Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
    $second = chan102AlertRun();
    $emission = DocumentAlertEmission::query()->sole();

    expect($first->sentAlerts)->toBe(1)
        ->and($second->sentAlerts)->toBe(0)
        ->and($second->alreadyTreatedAlerts)->toBe(1)
        ->and(DocumentAlertEmission::query()->count())->toBe(1)
        ->and($director->notifications()->count())->toBe(1)
        ->and($emission->alert_type)->toBe(DocumentAlertType::AfterExpiration)
        ->and($emission->expires_at->toDateString())->toBe('2026-12-31');
});

it('n’envoie aucune alerte pour une date sans échéance due, sans expiration ou document archivé', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    chan102AlertDocument('2027-01-15');
    chan102AlertDocument(null, 'Sans expiration');
    chan102AlertDocument('2027-01-08', 'Document archivé', 'archived');

    $summary = chan102AlertRun();

    expect($summary->detectedAlerts)->toBe(0)
        ->and($summary->sentAlerts)->toBe(0)
        ->and(DocumentAlertEmission::query()->count())->toBe(0)
        ->and($director->notifications()->count())->toBe(0);
});

it('ne prend en compte que la version courante pour la détection', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    $target = chan102AlertDocument('2027-01-08');
    $current = DocumentVersion::factory()
        ->forDocument($target['document'])
        ->create([
            'version_number' => 2,
            'expires_at' => '2027-02-15',
        ]);

    expect(chan102AlertRun()->sentAlerts)->toBe(0)
        ->and(DocumentAlertEmission::query()->count())->toBe(0);

    $current->update(['expires_at' => '2027-01-08']);

    expect(chan102AlertRun()->sentAlerts)->toBe(1)
        ->and(DocumentAlertEmission::query()->sole()->document_version_id)->toBe($current->id);
});

it('respecte la désactivation globale, de règle, de canal et l’absence de destinataire', function (): void {
    $director = chan102AlertRecipient();

    chan102AlertSettings($director, [$director->id], isEnabled: false, email: false);
    chan102AlertDocument('2027-01-08');
    expect(chan102AlertRun()->sentAlerts)->toBe(0);

    DocumentAlertSetting::query()->delete();
    DocumentAlertEmission::query()->delete();

    chan102AlertSettings(
        $director,
        [$director->id],
        email: false,
        beforeRules: [
            new DocumentAlertRuleData(30, true),
            new DocumentAlertRuleData(15, true),
            new DocumentAlertRuleData(7, false),
        ],
    );
    expect(chan102AlertRun()->sentAlerts)->toBe(0)
        ->and(DocumentAlertEmission::query()->count())->toBe(0);

    DocumentAlertSetting::query()->delete();
    chan102AlertSettings($director, [$director->id], email: false);
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Client canaux']);
    $doc = chan102AlertDocument('2027-01-08', client: $client);
    DocumentAlertEmission::query()->delete();

    chan102AlertSettings($director, [$director->id], inApp: false, email: false);
    expect(chan102AlertRun()->sentAlerts)->toBe(0)
        ->and(DocumentAlertEmission::query()->count())->toBe(0);

    DocumentAlertSetting::query()->delete();
    chan102AlertSettings($director, [], email: false);
    expect(chan102AlertRun()->sentAlerts)->toBe(0)
        ->and(DocumentAlertEmission::query()->count())->toBe(0);

    expect($doc['document']->id)->toBeGreaterThan(0);
});

it('n’envoie que sur les canaux activés', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], inApp: false, email: true);
    chan102AlertDocument('2027-01-08');

    $summary = chan102AlertRun();

    expect($summary->sentAlerts)->toBe(1)
        ->and(DocumentAlertEmission::query()->sole()->channel)->toBe(DocumentAlertChannel::Email)
        ->and($director->notifications()->count())->toBe(0);
});

it('envoie à plusieurs destinataires et sur plusieurs canaux sans doublon à la réexécution', function (): void {
    $first = chan102AlertRecipient('Premier destinataire');
    $second = chan102AlertRecipient('Second destinataire');
    chan102AlertSettings($first, [$first->id, $second->id]);
    chan102AlertDocument('2027-01-08');

    $firstRun = chan102AlertRun();
    $secondRun = chan102AlertRun();

    expect($firstRun->detectedAlerts)->toBe(4)
        ->and($firstRun->sentAlerts)->toBe(4)
        ->and($secondRun->detectedAlerts)->toBe(0)
        ->and($secondRun->sentAlerts)->toBe(0)
        ->and($secondRun->alreadyTreatedAlerts)->toBe(4)
        ->and(DocumentAlertEmission::query()->count())->toBe(4)
        ->and($first->notifications()->count())->toBe(1)
        ->and($second->notifications()->count())->toBe(1);
});

it('ignore les destinataires sans permission documentaire ou non vérifiés', function (): void {
    $director = chan102AlertRecipient('Directeur autorisé');
    $unauthorized = User::factory()->create(['name' => 'Sans permission']);
    $unverified = User::factory()->unverified()->create(['name' => 'Non vérifié']);
    $unverified->assignRole('DIR');
    $setting = chan102AlertSettings($director, [$director->id, $unauthorized->id], email: false);
    $setting->recipients()->attach($unverified->id);
    chan102AlertDocument('2027-01-08');

    $summary = chan102AlertRun();

    expect($summary->sentAlerts)->toBe(1)
        ->and($summary->skippedAlerts)->toBe(2)
        ->and(DocumentAlertEmission::query()->count())->toBe(1)
        ->and(DocumentAlertEmission::query()->sole()->user_id)->toBe($director->id)
        ->and($unauthorized->notifications()->count())->toBe(0)
        ->and($unverified->notifications()->count())->toBe(0);
});

it('applique la configuration versionnée applicable à la date du traitement', function (): void {
    $actor = chan102AlertRecipient('Administrateur alertes');
    $firstRecipient = chan102AlertRecipient('Destinataire janvier');
    $secondRecipient = chan102AlertRecipient('Destinataire février');
    chan102AlertSettings(
        $actor,
        [$firstRecipient->id],
        email: false,
        beforeRules: [
            new DocumentAlertRuleData(30, true),
            new DocumentAlertRuleData(15, false),
            new DocumentAlertRuleData(7, false),
        ],
        onExpiration: false,
        afterExpiration: false,
    );
    chan102AlertDocument('2027-01-31');

    expect(chan102AlertRun()->sentAlerts)->toBe(1);

    Carbon::setTestNow(Carbon::parse('2027-01-10 10:00:00', 'UTC'));
    chan102AlertSettings(
        $actor,
        [$secondRecipient->id],
        email: false,
        beforeRules: [
            new DocumentAlertRuleData(30, true),
            new DocumentAlertRuleData(15, true),
            new DocumentAlertRuleData(7, false),
        ],
        onExpiration: false,
        afterExpiration: false,
    );

    Carbon::setTestNow(Carbon::parse('2027-01-16 10:00:00', 'UTC'));
    chan102AlertRun();

    $rows = DocumentAlertEmission::query()
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->user_id)->toBe($firstRecipient->id)
        ->and($rows[0]->days_before)->toBe(30)
        ->and($rows[1]->user_id)->toBe($secondRecipient->id)
        ->and($rows[1]->days_before)->toBe(15);
});

it('recalcule les alertes futures après modification de la date d’expiration et conserve l’historique', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    $target = chan102AlertDocument('2027-01-31');

    expect(chan102AlertRun()->sentAlerts)->toBe(1)
        ->and(DocumentAlertEmission::query()->sole()->expires_at->toDateString())->toBe('2027-01-31');

    $target['version']->update(['expires_at' => '2027-02-15']);

    expect(chan102AlertRun()->sentAlerts)->toBe(0)
        ->and(DocumentAlertEmission::query()->count())->toBe(1);

    Carbon::setTestNow(Carbon::parse('2027-01-16 10:00:00', 'UTC'));

    expect(chan102AlertRun()->sentAlerts)->toBe(1);

    $rows = DocumentAlertEmission::query()->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->expires_at->toDateString())->toBe('2027-01-31')
        ->and($rows[1]->expires_at->toDateString())->toBe('2027-02-15')
        ->and($rows[1]->document_version_id)->toBe($target['version']->id);
});

it('oriente les futures alertes vers la nouvelle version et conserve celles de l’ancienne', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    $target = chan102AlertDocument('2027-01-31');

    expect(chan102AlertRun()->sentAlerts)->toBe(1);

    $newVersion = DocumentVersion::factory()
        ->forDocument($target['document'])
        ->create([
            'version_number' => 2,
            'expires_at' => '2027-03-02',
        ]);

    expect(chan102AlertRun()->sentAlerts)->toBe(0)
        ->and(DocumentAlertEmission::query()->count())->toBe(1);

    Carbon::setTestNow(Carbon::parse('2027-01-31 10:00:00', 'UTC'));

    expect(chan102AlertRun()->sentAlerts)->toBe(1);

    $rows = DocumentAlertEmission::query()->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->document_version_id)->toBe($target['version']->id)
        ->and($rows[1]->document_version_id)->toBe($newVersion->id);
});

it('échoue sans interrompre le traitement, reprend l’envoi et conserve l’historique', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    chan102AlertDocument('2027-01-08');
    $shouldFail = true;

    Event::listen(NotificationSending::class, static function () use (&$shouldFail): void {
        if ($shouldFail) {
            throw new RuntimeException('Transport SMTP indisponible');
        }
    });

    $failedRun = chan102AlertRun();
    $failed = DocumentAlertEmission::query()->sole();

    expect($failedRun->failedAlerts)->toBe(1)
        ->and($failedRun->sentAlerts)->toBe(0)
        ->and($failed->status)->toBe(DocumentAlertEmissionStatus::Failed)
        ->and($failed->attempts)->toBe(1)
        ->and($failed->last_error)->toContain('Transport SMTP indisponible')
        ->and($failed->sent_at)->toBeNull()
        ->and($director->notifications()->count())->toBe(0);

    $shouldFail = false;
    $retryRun = chan102AlertRun();
    $sent = $failed->fresh();

    expect($retryRun->sentAlerts)->toBe(1)
        ->and($retryRun->failedAlerts)->toBe(0)
        ->and($sent?->status)->toBe(DocumentAlertEmissionStatus::Sent)
        ->and($sent?->attempts)->toBe(2)
        ->and($sent?->last_error)->toBeNull()
        ->and($sent?->sent_at)->not->toBeNull()
        ->and($director->notifications()->count())->toBe(1);

    $thirdRun = chan102AlertRun();

    expect($thirdRun->sentAlerts)->toBe(0)
        ->and($thirdRun->alreadyTreatedAlerts)->toBe(1)
        ->and(DocumentAlertEmission::query()->count())->toBe(1)
        ->and($director->notifications()->count())->toBe(1);
});

it('réserve atomiquement une émission et récupère un traitement bloqué expiré', function (): void {
    $director = chan102AlertRecipient();
    $target = chan102AlertDocument('2027-01-08');
    $registry = app(DocumentAlertEmissionRegistry::class);
    $candidate = new DocumentAlertCandidate(
        documentId: $target['document']->id,
        documentVersionId: $target['version']->id,
        clientId: $target['client']->id,
        documentTitle: $target['document']->title,
        categoryName: 'Contrat',
        expiresAt: CarbonImmutable::parse('2027-01-08', 'UTC'),
        alertType: DocumentAlertType::BeforeExpiration,
        daysBefore: 7,
    );

    $first = $registry->register($candidate, $director->id, DocumentAlertChannel::InApp);
    $second = $registry->register($candidate, $director->id, DocumentAlertChannel::InApp);

    expect($first['created'])->toBeTrue()
        ->and($second['created'])->toBeFalse()
        ->and($second['emission']->id)->toBe($first['emission']->id);

    $claimed = $registry->claim($first['emission']);
    $concurrentClaim = $registry->claim($first['emission']);

    expect($claimed)->not->toBeNull()
        ->and($concurrentClaim)->toBeNull()
        ->and($claimed?->attempts)->toBe(1)
        ->and($claimed?->status)->toBe(DocumentAlertEmissionStatus::Processing)
        ->and($claimed?->claim_token)->not->toBeEmpty()
        ->and($claimed?->lease_expires_at)->not->toBeNull();

    DB::table('document_alert_emissions')
        ->where('id', $first['emission']->id)
        ->update([
            'lease_expires_at' => now()
                ->subMinutes(DocumentAlertLeasePolicy::LEASE_DURATION_MINUTES + 1)
                ->toDateTimeString(),
        ]);

    $recovered = $registry->claim($first['emission']->fresh() ?? $first['emission']);

    expect($recovered)->not->toBeNull()
        ->and($recovered?->attempts)->toBe(2)
        ->and($recovered?->claim_token)->not->toBe($claimed?->claim_token);
});

it('exécute le traitement via la commande Artisan avec des indicateurs exploitables', function (): void {
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    chan102AlertDocument('2027-01-08');

    $this->artisan('documents:alerts:dispatch')
        ->expectsOutputToContain('Alertes documentaires : 1 document(s) examiné(s), 1 alerte(s) détectée(s), 1 envoyée(s), 0 déjà traitée(s), 0 ignorée(s), 0 échec(s).')
        ->assertSuccessful();

    $this->artisan('documents:alerts:dispatch')
        ->expectsOutputToContain('1 déjà traitée(s)')
        ->assertSuccessful();
});

it('gère les bornes calendaires de mois, d’année et d’année bissextile', function (string $today, string $expiresAt): void {
    Carbon::setTestNow(Carbon::parse($today.' 10:00:00', 'UTC'));
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    chan102AlertDocument($expiresAt);

    $summary = chan102AlertRun();
    $emission = DocumentAlertEmission::query()->sole();

    expect($summary->sentAlerts)->toBe(1)
        ->and($emission->alert_type)->toBe(DocumentAlertType::BeforeExpiration)
        ->and($emission->days_before)->toBe(30)
        ->and($emission->expires_at->toDateString())->toBe($expiresAt);
})->with([
    'passage d’année' => ['2027-01-01', '2027-01-31'],
    'février non bissextile' => ['2027-01-30', '2027-03-01'],
    'février bissextile' => ['2028-02-14', '2028-03-15'],
]);

it('raisonne en date calendaire dans le fuseau horaire configuré', function (): void {
    config(['app.timezone' => 'Europe/Paris']);
    Carbon::setTestNow(Carbon::parse('2027-01-01 23:30:00', 'UTC'));
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    chan102AlertDocument('2027-01-09');

    $summary = chan102AlertRun();
    $emission = DocumentAlertEmission::query()->sole();

    expect($summary->sentAlerts)->toBe(1)
        ->and($emission->alert_type)->toBe(DocumentAlertType::BeforeExpiration)
        ->and($emission->days_before)->toBe(7)
        ->and($emission->expires_at->toDateString())->toBe('2027-01-09');
});

it('calcule les jours calendaires à travers un changement d’heure', function (): void {
    config(['app.timezone' => 'Europe/Paris']);
    Carbon::setTestNow(Carbon::parse('2027-03-27 12:00:00', 'UTC'));
    $director = chan102AlertRecipient();
    chan102AlertSettings($director, [$director->id], email: false);
    chan102AlertDocument('2027-04-26');

    $summary = chan102AlertRun();
    $emission = DocumentAlertEmission::query()->sole();

    expect($summary->sentAlerts)->toBe(1)
        ->and($emission->days_before)->toBe(30)
        ->and($emission->expires_at->toDateString())->toBe('2027-04-26');
});

it('intègre la commande au scheduler sans infrastructure concurrente distincte', function (): void {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('documents:alerts:dispatch')
        ->assertSuccessful();
});
