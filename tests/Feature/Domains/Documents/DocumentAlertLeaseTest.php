<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\SendDocumentAlertEmission;
use App\Domains\Documents\Actions\SendDueDocumentAlerts;
use App\Domains\Documents\Actions\UpdateDocumentAlertSettings;
use App\Domains\Documents\Console\Commands\DispatchDocumentAlerts;
use App\Domains\Documents\Data\DocumentAlertCandidate;
use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Data\DocumentAlertLeasePolicy;
use App\Domains\Documents\Data\DocumentAlertNotificationData;
use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentAlertEmission;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Notifications\DocumentExpirationAlertNotification;
use App\Domains\Documents\Services\DocumentAlertEmissionRegistry;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function chan102LeaseRecipient(string $name = 'Destinataire bail'): User
{
    $user = User::factory()->create(['name' => $name]);
    $user->assignRole('DIR');

    return $user;
}

function chan102LeaseConfigure(User $actor, array $recipientIds): DocumentAlertSetting
{
    return app(UpdateDocumentAlertSettings::class)->handle(
        $actor,
        new DocumentAlertSettingsData(
            isEnabled: true,
            inAppNotificationsEnabled: true,
            emailNotificationsEnabled: false,
            beforeExpirationRules: [
                new DocumentAlertRuleData(30, true),
                new DocumentAlertRuleData(15, true),
                new DocumentAlertRuleData(7, true),
            ],
            onExpirationEnabled: true,
            afterExpirationEnabled: true,
            recipientIds: $recipientIds,
        ),
    );
}

/**
 * @return array{document: Document, version: DocumentVersion, client: Client}
 */
function chan102LeaseTarget(): array
{
    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Bâtir Ouest Construction']);
    $category = DocumentCategory::query()->firstOrCreate(
        ['code' => 'contrat'],
        [
            'name' => 'Contrat',
            'description' => null,
            'is_active' => true,
            'sort_order' => 0,
        ],
    );
    $document = Document::factory()
        ->forClient($client->id)
        ->forCategory($category)
        ->create([
            'title' => 'Contrat de travaux',
            'status' => 'active',
        ]);
    $version = DocumentVersion::factory()
        ->forDocument($document)
        ->create([
            'version_number' => 1,
            'expires_at' => '2027-01-08',
        ]);

    return ['document' => $document, 'version' => $version, 'client' => $client];
}

/**
 * @param  array{document: Document, version: DocumentVersion, client: Client}  $target
 */
function chan102LeaseCandidate(array $target): DocumentAlertCandidate
{
    return new DocumentAlertCandidate(
        documentId: $target['document']->id,
        documentVersionId: $target['version']->id,
        clientId: $target['client']->id,
        documentTitle: $target['document']->title,
        categoryName: 'Contrat',
        expiresAt: CarbonImmutable::parse('2027-01-08', 'UTC'),
        alertType: DocumentAlertType::BeforeExpiration,
        daysBefore: 7,
    );
}

/**
 * @param  array{document: Document, version: DocumentVersion, client: Client}  $target
 */
function chan102LeaseNotification(array $target): DocumentExpirationAlertNotification
{
    return new DocumentExpirationAlertNotification(
        new DocumentAlertNotificationData(
            documentId: $target['document']->id,
            documentVersionId: $target['version']->id,
            clientId: $target['client']->id,
            clientName: 'Bâtir Ouest Construction',
            documentTitle: $target['document']->title,
            categoryName: 'Contrat',
            expiresAt: CarbonImmutable::parse('2027-01-08', 'UTC'),
            alertType: DocumentAlertType::BeforeExpiration,
            daysBefore: 7,
            daysUntilExpiration: 7,
        ),
        DocumentAlertChannel::InApp,
    );
}

it('réserve atomiquement une émission avec un jeton unique et un bail valide', function (): void {
    $recipient = chan102LeaseRecipient();
    $target = chan102LeaseTarget();
    $registry = app(DocumentAlertEmissionRegistry::class);
    $registration = $registry->register(chan102LeaseCandidate($target), $recipient->id, DocumentAlertChannel::InApp);

    $claimed = $registry->claim($registration['emission']);
    $concurrentClaim = $registry->claim($registration['emission']);

    expect($claimed)->not->toBeNull()
        ->and($concurrentClaim)->toBeNull()
        ->and($claimed?->status)->toBe(DocumentAlertEmissionStatus::Processing)
        ->and($claimed?->attempts)->toBe(1)
        ->and($claimed?->claim_token)->not->toBeEmpty()
        ->and($claimed?->lease_expires_at?->toDateTimeString())->toBe('2027-01-01 10:15:00')
        ->and($registration['emission']->fresh()?->claim_token)->toBe($claimed?->claim_token)
        ->and($registration['emission']->fresh()?->attempts)->toBe(1);
});

it('ne récupère pas une réservation pendant que son bail renouvelé reste valide', function (): void {
    $recipient = chan102LeaseRecipient();
    $target = chan102LeaseTarget();
    $registry = app(DocumentAlertEmissionRegistry::class);
    $registration = $registry->register(chan102LeaseCandidate($target), $recipient->id, DocumentAlertChannel::InApp);
    $first = $registry->claim($registration['emission']);

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:10:00', 'UTC'));
    $renewed = $registry->renewLease($first ?? $registration['emission']);

    expect($renewed)->not->toBeNull()
        ->and($renewed?->claim_token)->toBe($first?->claim_token)
        ->and($renewed?->lease_expires_at?->toDateTimeString())->toBe('2027-01-01 10:25:00');

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:20:00', 'UTC'));
    expect($registry->claim($registration['emission']))->toBeNull();

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:26:00', 'UTC'));
    $recovered = $registry->claim($registration['emission']);

    expect($recovered)->not->toBeNull()
        ->and($recovered?->claim_token)->not->toBe($first?->claim_token)
        ->and($recovered?->attempts)->toBe(2);
});

it('invalide l ancien propriétaire après récupération et permet au nouveau de clôturer en envoyé', function (): void {
    $recipient = chan102LeaseRecipient();
    $target = chan102LeaseTarget();
    $registry = app(DocumentAlertEmissionRegistry::class);
    $registration = $registry->register(chan102LeaseCandidate($target), $recipient->id, DocumentAlertChannel::InApp);
    $oldOwner = $registry->claim($registration['emission']);

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:16:00', 'UTC'));
    $newOwner = $registry->claim($registration['emission']);

    expect($oldOwner)->not->toBeNull()
        ->and($newOwner)->not->toBeNull()
        ->and($oldOwner?->claim_token)->not->toBe($newOwner?->claim_token)
        ->and($registry->renewLease($oldOwner ?? $registration['emission']))->toBeNull()
        ->and($registry->markSent($oldOwner ?? $registration['emission']))->toBeFalse()
        ->and($registry->markFailed($oldOwner ?? $registration['emission'], 'Ancien jeton'))->toBeFalse();

    $row = DocumentAlertEmission::query()->findOrFail($registration['emission']->id);

    expect($row->status)->toBe(DocumentAlertEmissionStatus::Processing)
        ->and($row->claim_token)->toBe($newOwner?->claim_token)
        ->and($row->attempts)->toBe(2)
        ->and($row->last_error)->toBeNull()
        ->and($row->sent_at)->toBeNull();

    $renewed = $registry->renewLease($newOwner ?? $registration['emission']);

    expect($renewed)->not->toBeNull()
        ->and($registry->markSent($renewed ?? $newOwner ?? $registration['emission']))->toBeTrue()
        ->and($registry->markSent($oldOwner ?? $registration['emission']))->toBeFalse()
        ->and($registry->markFailed($oldOwner ?? $registration['emission'], 'Ancien jeton'))->toBeFalse();

    $sent = DocumentAlertEmission::query()->findOrFail($registration['emission']->id);

    expect($sent->status)->toBe(DocumentAlertEmissionStatus::Sent)
        ->and($sent->claim_token)->toBeNull()
        ->and($sent->lease_expires_at)->toBeNull()
        ->and($sent->sent_at)->not->toBeNull()
        ->and($sent->attempts)->toBe(2);
});

it('permet au nouveau propriétaire de clôturer en échec sans qu un ancien jeton ne le modifie', function (): void {
    $recipient = chan102LeaseRecipient();
    $target = chan102LeaseTarget();
    $registry = app(DocumentAlertEmissionRegistry::class);
    $registration = $registry->register(chan102LeaseCandidate($target), $recipient->id, DocumentAlertChannel::InApp);
    $oldOwner = $registry->claim($registration['emission']);

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:16:00', 'UTC'));
    $newOwner = $registry->claim($registration['emission']);
    $renewed = $registry->renewLease($newOwner ?? $registration['emission']);

    expect($renewed)->not->toBeNull()
        ->and($registry->markFailed($renewed ?? $newOwner ?? $registration['emission'], 'Échec simulé'))->toBeTrue()
        ->and($registry->markFailed($oldOwner ?? $registration['emission'], 'Ancien jeton'))->toBeFalse()
        ->and($registry->markSent($oldOwner ?? $registration['emission']))->toBeFalse();

    $failed = DocumentAlertEmission::query()->findOrFail($registration['emission']->id);

    expect($failed->status)->toBe(DocumentAlertEmissionStatus::Failed)
        ->and($failed->claim_token)->toBeNull()
        ->and($failed->lease_expires_at)->toBeNull()
        ->and($failed->last_error)->toBe('Échec simulé')
        ->and($failed->sent_at)->toBeNull();
});

it('empêche un ancien propriétaire d envoyer après récupération et laisse le nouveau envoyer une seule fois', function (): void {
    $recipient = chan102LeaseRecipient();
    $target = chan102LeaseTarget();
    $registry = app(DocumentAlertEmissionRegistry::class);
    $registration = $registry->register(chan102LeaseCandidate($target), $recipient->id, DocumentAlertChannel::InApp);
    $oldOwner = $registry->claim($registration['emission']);

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:16:00', 'UTC'));
    $newOwner = $registry->claim($registration['emission']);
    $sender = app(SendDocumentAlertEmission::class);
    $notification = chan102LeaseNotification($target);

    expect($oldOwner)->not->toBeNull()
        ->and($newOwner)->not->toBeNull()
        ->and($sender->handle($recipient, $oldOwner ?? $registration['emission'], $notification))->toBeFalse()
        ->and($recipient->notifications()->count())->toBe(0)
        ->and(DocumentAlertEmission::query()->findOrFail($registration['emission']->id)->status)
        ->toBe(DocumentAlertEmissionStatus::Processing)
        ->and($sender->handle($recipient, $newOwner ?? $registration['emission'], $notification))->toBeTrue()
        ->and($recipient->notifications()->count())->toBe(1)
        ->and(DocumentAlertEmission::query()->findOrFail($registration['emission']->id)->status)
        ->toBe(DocumentAlertEmissionStatus::Sent)
        ->and($registry->markSent($oldOwner ?? $registration['emission']))->toBeFalse()
        ->and($registry->markFailed($oldOwner ?? $registration['emission'], 'Ancien jeton'))->toBeFalse()
        ->and($recipient->notifications()->count())->toBe(1);
});

it('empêche un processus ancien toujours actif de provoquer un second envoi après récupération complète', function (): void {
    $recipient = chan102LeaseRecipient();
    chan102LeaseConfigure($recipient, [$recipient->id]);
    $target = chan102LeaseTarget();
    $registry = app(DocumentAlertEmissionRegistry::class);
    $registration = $registry->register(chan102LeaseCandidate($target), $recipient->id, DocumentAlertChannel::InApp);
    $oldOwner = $registry->claim($registration['emission']);

    Carbon::setTestNow(Carbon::parse('2027-01-01 10:16:00', 'UTC'));
    $summary = app(SendDueDocumentAlerts::class)->handle();

    expect($summary->sentAlerts)->toBe(1)
        ->and($recipient->notifications()->count())->toBe(1);

    $staleSend = app(SendDocumentAlertEmission::class)->handle(
        $recipient,
        $oldOwner ?? $registration['emission'],
        chan102LeaseNotification($target),
    );

    expect($staleSend)->toBeFalse()
        ->and($recipient->notifications()->count())->toBe(1)
        ->and(DocumentAlertEmission::query()->count())->toBe(1)
        ->and(DocumentAlertEmission::query()->sole()->status)->toBe(DocumentAlertEmissionStatus::Sent);
});

it('renouvelle le verrou global pendant une exécution longue de la commande', function (): void {
    $first = chan102LeaseRecipient('Premier destinataire');
    $second = chan102LeaseRecipient('Deuxième destinataire');
    $third = chan102LeaseRecipient('Troisième destinataire');
    $recipients = [$first, $second, $third];
    chan102LeaseConfigure($first, array_map(static fn (User $user): int => $user->id, $recipients));
    chan102LeaseTarget();

    $lockAvailableDuringSend = [];
    $sendCount = 0;

    Event::listen(NotificationSending::class, static function () use (&$lockAvailableDuringSend, &$sendCount): void {
        $sendCount++;
        $probe = Cache::lock(
            DispatchDocumentAlerts::LOCK_NAME,
            DocumentAlertLeasePolicy::COMMAND_LOCK_TTL_SECONDS,
        );
        $acquired = (bool) $probe->get();

        if ($acquired) {
            $probe->release();
        }

        $lockAvailableDuringSend[] = $acquired;

        if ($sendCount <= 2) {
            Carbon::setTestNow(Carbon::now()->addMinutes(10));
        }
    });

    $this->artisan('documents:alerts:dispatch')
        ->expectsOutputToContain('3 alerte(s) détectée(s)')
        ->assertSuccessful();

    expect($sendCount)->toBe(3)
        ->and($lockAvailableDuringSend)->toBe([false, false, false])
        ->and($first->notifications()->count())->toBe(1)
        ->and($second->notifications()->count())->toBe(1)
        ->and($third->notifications()->count())->toBe(1)
        ->and(DocumentAlertEmission::query()->where('status', DocumentAlertEmissionStatus::Sent->value)->count())->toBe(3);

    $probe = Cache::lock(
        DispatchDocumentAlerts::LOCK_NAME,
        DocumentAlertLeasePolicy::COMMAND_LOCK_TTL_SECONDS,
    );

    expect((bool) $probe->get())->toBeTrue();

    $probe->release();
});

it('harmonise les durées de bail, de verrou de commande et de verrou du scheduler', function (): void {
    expect(DocumentAlertLeasePolicy::COMMAND_LOCK_TTL_SECONDS)
        ->toBe(DocumentAlertLeasePolicy::LEASE_DURATION_MINUTES * 60)
        ->and(DocumentAlertLeasePolicy::SCHEDULER_OVERLAP_TTL_MINUTES)
        ->toBeGreaterThan(DocumentAlertLeasePolicy::LEASE_DURATION_MINUTES);
});
