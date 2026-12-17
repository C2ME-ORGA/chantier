<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\SendDueDocumentAlerts;
use App\Domains\Documents\Actions\UpdateDocumentAlertSettings;
use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertNotificationData;
use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Notifications\DocumentExpirationAlertNotification;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
    Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('enregistre la notification interne avec les informations utiles et un lien protégé', function (): void {
    $recipient = User::factory()->create(['name' => 'Alice Directrice']);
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
    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'expires_at' => '2027-01-31',
    ]);

    app(SendDueDocumentAlerts::class)->handle();

    $notification = $recipient->notifications()->sole();
    $data = $notification->data;
    $documentUrl = route('filament.admin.pages.documents.{document}.consultation', [
        'document' => $document->id,
    ]);

    expect($notification->type)->toBe(DocumentExpirationAlertNotification::class)
        ->and($data['event'])->toBe('document.expiration.alert')
        ->and($data['client_name'])->toBe('Bâtir Ouest Construction')
        ->and($data['document_title'])->toBe('Contrat de travaux')
        ->and($data['category_name'])->toBe('Contrat')
        ->and($data['expires_at'])->toBe('2027-01-31')
        ->and($data['alert_type'])->toBe(DocumentAlertType::BeforeExpiration->value)
        ->and($data['message'])->toContain('J-30')
        ->and($data['document_id'])->toBe($document->id)
        ->and($data['document_url'])->toBe($documentUrl)
        ->and($data['document_url'])->toContain('/admin/documents/'.$document->id.'/consultation')
        ->and($data['document_url'])->not->toContain('/storage/')
        ->and($data['document_url'])->not->toContain('/download')
        ->and($data['client_url'])->toContain('/admin/clients/'.$client->id.'/consultation');

    $this->get($documentUrl)->assertRedirect();
});

it('envoie un e-mail professionnel contenant le client, le document, l’échéance et le lien protégé', function (): void {
    $recipient = User::factory()->create(['name' => 'Alice Directrice']);
    $recipient->assignRole('DIR');
    app(UpdateDocumentAlertSettings::class)->handle(
        $recipient,
        new DocumentAlertSettingsData(
            isEnabled: true,
            inAppNotificationsEnabled: false,
            emailNotificationsEnabled: true,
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
    DocumentVersion::factory()->forDocument($document)->create([
        'version_number' => 1,
        'expires_at' => '2027-01-31',
    ]);

    $sentMessages = [];
    Event::listen(MessageSent::class, static function (MessageSent $event) use (&$sentMessages): void {
        $sentMessages[] = $event;
    });

    app(SendDueDocumentAlerts::class)->handle();

    $documentUrl = route('filament.admin.pages.documents.{document}.consultation', [
        'document' => $document->id,
    ]);

    expect($sentMessages)->toHaveCount(1);

    $email = $sentMessages[0]->message;

    expect($email->getSubject())->toContain('[C2ME] Échéance documentaire J-30')
        ->and($email->getSubject())->toContain('Contrat de travaux')
        ->and((string) $email->getHtmlBody())->toContain('Bâtir Ouest Construction')
        ->and((string) $email->getHtmlBody())->toContain('Contrat de travaux')
        ->and((string) $email->getHtmlBody())->toContain('Contrat')
        ->and((string) $email->getHtmlBody())->toContain('31/01/2027')
        ->and((string) $email->getHtmlBody())->toContain('J-30')
        ->and((string) $email->getHtmlBody())->toContain($documentUrl)
        ->and((string) $email->getHtmlBody())->not->toContain('/storage/')
        ->and($email->getAttachments())->toBe([])
        ->and($recipient->notifications()->count())->toBe(0);
});

it('adapte le message au jour J et à l’expiration dépassée', function (): void {
    $user = User::factory()->create(['name' => 'Alice']);

    $base = [
        'documentId' => 1,
        'documentVersionId' => 1,
        'clientId' => 1,
        'clientName' => 'Client Test',
        'documentTitle' => 'Document Test',
        'categoryName' => null,
        'expiresAt' => CarbonImmutable::parse('2027-01-01', 'UTC'),
    ];

    $onExpiration = new DocumentExpirationAlertNotification(
        new DocumentAlertNotificationData(
            ...$base,
            alertType: DocumentAlertType::OnExpiration,
            daysBefore: null,
            daysUntilExpiration: 0,
        ),
        DocumentAlertChannel::Email,
    );
    $afterExpiration = new DocumentExpirationAlertNotification(
        new DocumentAlertNotificationData(
            ...$base,
            alertType: DocumentAlertType::AfterExpiration,
            daysBefore: null,
            daysUntilExpiration: -3,
        ),
        DocumentAlertChannel::Email,
    );

    expect($onExpiration->situationLabel())->toContain('expire aujourd’hui')
        ->and($onExpiration->toMail($user)->subject)->toContain('Document expiré aujourd’hui')
        ->and($afterExpiration->situationLabel())->toContain('expiré depuis 3 jours')
        ->and($afterExpiration->toMail($user)->subject)->toContain('Document expiré');
});
