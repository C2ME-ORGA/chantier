<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\SendDueDocumentAlerts;
use App\Domains\Documents\Actions\UpdateDocumentAlertSettings;
use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentAlertEmission;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RbacCatalogSeeder;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('détecte, envoie et déduplique les alertes documentaires sur MariaDB', function (): void {
    $recipient = User::factory()->create(['name' => 'Destinataire MariaDB']);
    $recipient->assignRole('DIR');

    app(UpdateDocumentAlertSettings::class)->handle(
        $recipient,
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
            recipientIds: [$recipient->id],
        ),
    );

    $client = Client::factory()->create();
    $client->companyDetails()->create(['legal_name' => 'Client MariaDB']);
    $category = DocumentCategory::factory()->create([
        'code' => 'contrat-mariadb',
        'name' => 'Contrat MariaDB',
        'is_active' => true,
    ]);
    $document = Document::factory()
        ->forClient($client->id)
        ->forCategory($category)
        ->create([
            'title' => 'Contrat MariaDB',
            'status' => 'active',
        ]);
    $version = DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'expires_at' => '2027-01-31',
    ]);

    $first = app(SendDueDocumentAlerts::class)->handle();
    $second = app(SendDueDocumentAlerts::class)->handle();
    $emission = DocumentAlertEmission::query()->sole();

    expect($first->sentAlerts)->toBe(1)
        ->and($second->sentAlerts)->toBe(0)
        ->and($second->alreadyTreatedAlerts)->toBe(1)
        ->and($emission->document_version_id)->toBe($version->id)
        ->and($emission->alert_type)->toBe(DocumentAlertType::BeforeExpiration)
        ->and($emission->days_before)->toBe(30)
        ->and($emission->channel)->toBe(DocumentAlertChannel::InApp)
        ->and($emission->status)->toBe(DocumentAlertEmissionStatus::Sent)
        ->and($emission->attempts)->toBe(1)
        ->and($emission->expires_at->toDateString())->toBe('2027-01-31')
        ->and($recipient->notifications()->count())->toBe(1);
});
