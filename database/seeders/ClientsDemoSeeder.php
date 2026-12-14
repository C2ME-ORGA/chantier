<?php

namespace Database\Seeders;

use App\Domains\Clients\Actions\AddClientNote;
use App\Domains\Clients\Actions\ArchiveClient;
use App\Domains\Clients\Actions\ArchiveClientAddress;
use App\Domains\Clients\Actions\ArchiveClientContact;
use App\Domains\Clients\Actions\ArchiveClientEstablishment;
use App\Domains\Clients\Actions\CreateClient;
use App\Domains\Clients\Actions\CreateClientAddress;
use App\Domains\Clients\Actions\CreateClientCommercialCondition;
use App\Domains\Clients\Actions\CreateClientContact;
use App\Domains\Clients\Actions\CreateClientEstablishment;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientAddressType;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactFunction;
use App\Domains\Clients\Models\ClientContactFunctionAssignment;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use Database\Seeders\Support\DemoSeedClock;
use Database\Seeders\Support\DemoSeedRegistry;
use Database\Seeders\Support\DemoSeedReport;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

class ClientsDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new LogicException('ClientsDemoSeeder is disabled in production.');
        }

        // Primary contacts and primary contact methods require an active
        // transaction because their uniqueness checks use row locks.
        DB::transaction(function (): void {
            $this->seedDemoData();
        });
    }

    /**
     * Seed the rich demonstration client set through the domain Actions.
     *
     * The legacy run() method above is intentionally left untouched. This
     * method only creates missing registered records and never restores,
     * archives or edits records that already exist.
     */
    public function runRich(User $actor): DemoSeedReport
    {
        if (app()->isProduction()) {
            throw new LogicException('ClientsDemoSeeder::runRich is disabled in production.');
        }

        $registry = app(DemoSeedRegistry::class);
        $report = new DemoSeedReport;

        $addressTypes = $this->ensureAddressTypes($registry, $report);
        $contactFunctions = $this->ensureContactFunctions($registry, $report);

        $scenarios = [
            'batir-ouest' => fn () => $this->seedBatirOuest($actor, $registry, $report, $addressTypes, $contactFunctions),
            'atlantique-metallerie' => fn () => $this->seedAtlantiqueMetallerie($actor, $registry, $report, $addressTypes, $contactFunctions),
            'ville-montaigu' => fn () => $this->seedVilleMontaigu($actor, $registry, $report, $addressTypes, $contactFunctions),
            'industrielle-bocage' => fn () => $this->seedIndustrielleBocage($actor, $registry, $report, $addressTypes, $contactFunctions),
            'entreprise-generale-loire' => fn () => $this->seedEntrepriseGeneraleLoire($actor, $registry, $report, $addressTypes, $contactFunctions),
            'chantiers-navals-estuaire' => fn () => $this->seedChantiersNavalsEstuaire($actor, $registry, $report, $addressTypes, $contactFunctions),
            'sci-halles-maine' => fn () => $this->seedSciHallesMaine($actor, $registry, $report, $addressTypes, $contactFunctions),
            'camille-dupont' => fn () => $this->seedCamilleDupont($actor, $registry, $report, $addressTypes, $contactFunctions),
            'ancienne-structure-vendeenne' => fn () => $this->seedAncienneStructureVendeenne($actor, $registry, $report, $addressTypes, $contactFunctions),
            'atelier-marais' => fn () => $this->seedAtelierMarais($actor, $registry, $report, $addressTypes, $contactFunctions),
        ];

        foreach ($scenarios as $key => $scenario) {
            try {
                $scenario();
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    sprintf('Échec du scénario de démonstration « %s » : %s', $key, $exception->getMessage()),
                    0,
                    $exception,
                );
            }
        }

        return $report;
    }

    private function seedDemoData(): void
    {
        $company = Client::withoutEvents(fn () => Client::withArchived()->firstOrCreate(['reference' => 'DEMO-CLIENT-001'], ['type' => 'company']));
        $company->restoreArchived();
        $company->companyDetails()->firstOrCreate([], ['legal_name' => 'Entreprise Démonstration SARL', 'legal_form' => 'SARL', 'share_capital' => 10000]);
        $establishment = ClientEstablishment::withArchived()->firstOrCreate(['client_id' => $company->id, 'name' => 'Siège social'], ['is_head_office' => true]);
        $establishment->restoreArchived();

        $contact = ClientContact::withArchived()->firstOrCreate(['client_establishment_id' => $establishment->id, 'last_name' => 'Martin'], ['first_name' => 'Camille', 'job_title' => 'Direction', 'is_primary' => true]);
        $contact->restoreArchived();
        ClientContactMethod::withArchived()->firstOrCreate(['client_contact_id' => $contact->id, 'channel' => 'email', 'type' => 'professional'], ['value' => 'camille.martin@example.test', 'is_primary' => true]);

        $function = ClientContactFunction::firstOrCreate(['code' => 'DEMO_DECISION'], ['name' => 'Décideur', 'is_active' => true]);
        $contact->functionAssignments()->firstOrCreate(['client_contact_function_id' => $function->id], ['is_primary' => true]);

        $address = ClientAddress::withArchived()->firstOrCreate(['client_establishment_id' => $establishment->id, 'line_1' => '1 rue de la Démonstration'], ['postal_code' => '85600', 'city' => 'Montaigu-Vendée', 'country_code' => 'FR', 'country' => 'France']);
        $address->restoreArchived();
        $type = ClientAddressType::withArchived()->firstOrCreate(['code' => 'DEMO_BILLING'], ['name' => 'Facturation', 'is_system' => false, 'is_active' => true]);
        $type->restoreArchived();
        $address->typeAssignments()->firstOrCreate(['client_address_type_id' => $type->id], ['is_primary' => true]);

        $individual = Client::withoutEvents(fn () => Client::withArchived()->firstOrCreate(['reference' => 'DEMO-CLIENT-002'], ['type' => 'individual']));
        $individual->restoreArchived();
        $individual->individualDetails()->firstOrCreate([], ['title' => 'Mme', 'first_name' => 'Alex', 'last_name' => 'Exemple']);
        ClientContact::withArchived()->firstOrCreate(['client_id' => $individual->id, 'last_name' => 'Exemple'], ['first_name' => 'Alex', 'is_primary' => true]);
        $individual->notes()->firstOrCreate(['content' => 'Fiche de démonstration — données fictives uniquement.'], ['user_id' => User::query()->value('id'), 'noted_at' => now()]);

        $archived = Client::withoutEvents(fn () => Client::withArchived()->firstOrCreate(['reference' => 'DEMO-CLIENT-003'], ['type' => 'company']));
        $archived->archive();
    }

    /**
     * @return array<string, ClientAddressType>
     */
    private function ensureAddressTypes(DemoSeedRegistry $registry, DemoSeedReport $report): array
    {
        $definitions = [
            'headquarters' => ['code' => 'DEMO_HEADQUARTERS', 'name' => 'Siège social'],
            'billing' => ['code' => 'DEMO_BILLING', 'name' => 'Facturation'],
            'delivery' => ['code' => 'DEMO_DELIVERY', 'name' => 'Livraison'],
            'site' => ['code' => 'DEMO_SITE', 'name' => 'Chantier'],
        ];

        $types = [];

        foreach ($definitions as $key => $definition) {
            $registryKey = 'address-type.'.$key;
            $id = $registry->subjectId($registryKey);
            $type = $id === null ? null : ClientAddressType::withArchived()->find($id);

            if ($id !== null && ! $type instanceof ClientAddressType) {
                throw new RuntimeException(sprintf('Le type d’adresse de démonstration [%s] est introuvable.', $registryKey));
            }

            if ($type instanceof ClientAddressType) {
                $report->skipped('address_types');
            } else {
                $type = ClientAddressType::withArchived()->where('code', $definition['code'])->first();

                if ($type instanceof ClientAddressType) {
                    $registry->register($registryKey, 'address_type', (int) $type->getKey(), ClientAddressType::class, $definition);
                    $report->skipped('address_types');
                } else {
                    $type = ClientAddressType::create([
                        'code' => $definition['code'],
                        'name' => $definition['name'],
                        'is_system' => false,
                        'is_active' => true,
                    ]);

                    $registry->register($registryKey, 'address_type', (int) $type->getKey(), ClientAddressType::class, $definition);
                    $report->created('address_types');
                }
            }

            if ($type->archived_at !== null || ! $type->is_active) {
                throw new RuntimeException(sprintf('Le type d’adresse [%s] est archivé ou inactif.', $type->code));
            }

            $types[$key] = $type;
        }

        return $types;
    }

    /**
     * @return array<string, ClientContactFunction>
     */
    private function ensureContactFunctions(DemoSeedRegistry $registry, DemoSeedReport $report): array
    {
        $definitions = [
            'decision' => ['code' => 'DEMO_DECISION', 'name' => 'Décideur'],
            'commercial' => ['code' => 'DEMO_COMMERCIAL', 'name' => 'Commercial'],
            'works' => ['code' => 'DEMO_WORKS', 'name' => 'Responsable travaux'],
            'administrative' => ['code' => 'DEMO_ADMIN', 'name' => 'Administratif'],
            'technical' => ['code' => 'DEMO_TECHNICAL', 'name' => 'Technique'],
        ];

        $functions = [];

        foreach ($definitions as $key => $definition) {
            $registryKey = 'contact-function.'.$key;
            $id = $registry->subjectId($registryKey);
            $function = $id === null ? null : ClientContactFunction::query()->find($id);

            if ($id !== null && ! $function instanceof ClientContactFunction) {
                throw new RuntimeException(sprintf('La fonction contact de démonstration [%s] est introuvable.', $registryKey));
            }

            if ($function instanceof ClientContactFunction) {
                $report->skipped('contact_functions');
            } else {
                $function = ClientContactFunction::query()->where('code', $definition['code'])->first();

                if ($function instanceof ClientContactFunction) {
                    $registry->register($registryKey, 'contact_function', (int) $function->getKey(), ClientContactFunction::class, $definition);
                    $report->skipped('contact_functions');
                } else {
                    $function = ClientContactFunction::create([
                        'code' => $definition['code'],
                        'name' => $definition['name'],
                        'is_active' => true,
                    ]);

                    $registry->register($registryKey, 'contact_function', (int) $function->getKey(), ClientContactFunction::class, $definition);
                    $report->created('contact_functions');
                }
            }

            if (! $function->is_active) {
                throw new RuntimeException(sprintf('La fonction contact [%s] est inactive.', $function->code));
            }

            $functions[$key] = $function;
        }

        return $functions;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{client: Client, created: bool}
     */
    private function ensureClient(
        User $actor,
        string $key,
        string $label,
        string $createdAt,
        array $data,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): array {
        $registryKey = 'client.'.$key;
        $id = $registry->subjectId($registryKey);

        if ($id !== null) {
            $client = Client::withArchived()->find($id);

            if (! $client instanceof Client) {
                throw new RuntimeException(sprintf('Le client de démonstration [%s] est introuvable.', $registryKey));
            }

            $report->skipped('clients');
            $report->addClient($key, (int) $client->getKey(), (string) $client->reference, $label);

            return ['client' => $client, 'created' => false];
        }

        $client = DemoSeedClock::at(
            $createdAt,
            fn (): Client => app(CreateClient::class)->handle($actor, $data),
        );

        $registry->register($registryKey, 'client', (int) $client->getKey(), Client::class, ['key' => $key, 'label' => $label]);
        $report->created('clients');
        $report->addClient($key, (int) $client->getKey(), (string) $client->reference, $label);

        return ['client' => $client, 'created' => true];
    }

    /**
     * @return array{establishment: ClientEstablishment, created: bool}
     */
    private function ensureEstablishment(
        User $actor,
        Client $client,
        string $clientKey,
        string $key,
        string $name,
        bool $isHeadOffice,
        string $createdAt,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): array {
        $registryKey = 'establishment.'.$clientKey.'.'.$key;
        $id = $registry->subjectId($registryKey);

        if ($id !== null) {
            $establishment = ClientEstablishment::withArchived()->find($id);

            if (! $establishment instanceof ClientEstablishment) {
                throw new RuntimeException(sprintf('L’établissement de démonstration [%s] est introuvable.', $registryKey));
            }

            $report->skipped('establishments');

            return ['establishment' => $establishment, 'created' => false];
        }

        $establishment = DemoSeedClock::at(
            $createdAt,
            fn (): ClientEstablishment => app(CreateClientEstablishment::class)->handle($actor, $client, [
                'name' => $name,
                'siret' => null,
                'is_head_office' => $isHeadOffice,
            ]),
        );

        $registry->register($registryKey, 'establishment', (int) $establishment->getKey(), ClientEstablishment::class, [
            'client_key' => $clientKey,
            'key' => $key,
            'name' => $name,
        ]);
        $report->created('establishments');

        return ['establishment' => $establishment, 'created' => true];
    }

    /**
     * @param  array{client_establishment_id: int|null}  $owner
     * @param  list<array{channel: string, type: string|null, value: string, is_primary: bool}>  $methods
     * @param  list<string>  $functionKeys
     * @param  array<string, ClientContactFunction>  $functions
     * @return array{contact: ClientContact, created: bool}
     */
    private function ensureContact(
        User $actor,
        Client $client,
        string $clientKey,
        string $key,
        array $owner,
        ?string $title,
        ?string $firstName,
        string $lastName,
        ?string $jobTitle,
        bool $isPrimary,
        array $methods,
        array $functionKeys,
        array $functions,
        string $createdAt,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): array {
        $registryKey = 'contact.'.$clientKey.'.'.$key;
        $id = $registry->subjectId($registryKey);

        if ($id !== null) {
            $contact = ClientContact::withArchived()->find($id);

            if (! $contact instanceof ClientContact) {
                throw new RuntimeException(sprintf('Le contact de démonstration [%s] est introuvable.', $registryKey));
            }

            if ($contact->archived_at === null) {
                $this->assignFunctions($contact, $functionKeys, $functions);
            }

            $report->skipped('contacts');

            return ['contact' => $contact, 'created' => false];
        }

        $contact = DemoSeedClock::at(
            $createdAt,
            fn (): ClientContact => app(CreateClientContact::class)->handle($actor, $client, $owner + [
                'title' => $title,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'job_title' => $jobTitle,
                'is_primary' => $isPrimary,
                'methods' => $methods,
            ]),
        );

        $this->assignFunctions($contact, $functionKeys, $functions);

        $registry->register($registryKey, 'contact', (int) $contact->getKey(), ClientContact::class, [
            'client_key' => $clientKey,
            'key' => $key,
            'last_name' => $lastName,
            'first_name' => $firstName,
        ]);
        $report->created('contacts');

        return ['contact' => $contact, 'created' => true];
    }

    /**
     * @param  array{client_establishment_id: int|null}  $owner
     * @param  list<array{type: string, is_primary: bool}>  $types
     * @param  array<string, ClientAddressType>  $addressTypes
     * @return array{address: ClientAddress, created: bool}
     */
    private function ensureAddress(
        User $actor,
        Client $client,
        string $clientKey,
        string $key,
        array $owner,
        string $label,
        string $line1,
        string $postalCode,
        string $city,
        string $region,
        array $types,
        array $addressTypes,
        string $createdAt,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): array {
        $registryKey = 'address.'.$clientKey.'.'.$key;
        $id = $registry->subjectId($registryKey);

        if ($id !== null) {
            $address = ClientAddress::withArchived()->find($id);

            if (! $address instanceof ClientAddress) {
                throw new RuntimeException(sprintf('L’adresse de démonstration [%s] est introuvable.', $registryKey));
            }

            $report->skipped('addresses');

            return ['address' => $address, 'created' => false];
        }

        $typeRows = [];

        foreach ($types as $type) {
            $addressType = $addressTypes[$type['type']] ?? null;

            if (! $addressType instanceof ClientAddressType) {
                throw new LogicException(sprintf('Le type d’adresse [%s] est introuvable dans le référentiel de démonstration.', $type['type']));
            }

            $typeRows[] = [
                'client_address_type_id' => (int) $addressType->getKey(),
                'is_primary' => $type['is_primary'],
            ];
        }

        $address = DemoSeedClock::at(
            $createdAt,
            fn (): ClientAddress => app(CreateClientAddress::class)->handle($actor, $client, $owner + [
                'label' => $label,
                'line_1' => $line1,
                'line_2' => null,
                'line_3' => null,
                'postal_code' => $postalCode,
                'city' => $city,
                'region' => $region,
                'country_code' => 'FR',
                'country' => 'France',
                'types' => $typeRows,
            ]),
        );

        $registry->register($registryKey, 'address', (int) $address->getKey(), ClientAddress::class, [
            'client_key' => $clientKey,
            'key' => $key,
            'label' => $label,
        ]);
        $report->created('addresses');

        return ['address' => $address, 'created' => true];
    }

    private function ensureNote(
        User $actor,
        Client $client,
        string $clientKey,
        string $key,
        string $content,
        string $notedAt,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): void {
        $registryKey = 'note.'.$clientKey.'.'.$key;
        $id = $registry->subjectId($registryKey);

        if ($id !== null) {
            if (! ClientNote::query()->whereKey($id)->exists()) {
                throw new RuntimeException(sprintf('La note de démonstration [%s] est introuvable.', $registryKey));
            }

            $report->skipped('notes');

            return;
        }

        if ($client->archived_at !== null) {
            throw new RuntimeException(sprintf('Le client [%s] est archivé : la note [%s] ne peut pas être créée.', $clientKey, $key));
        }

        $note = DemoSeedClock::at(
            $notedAt,
            fn (): ClientNote => app(AddClientNote::class)->handle($actor, $client, [
                'content' => $content,
                'noted_at' => $notedAt,
            ]),
        );

        $registry->register($registryKey, 'note', (int) $note->getKey(), ClientNote::class, [
            'client_key' => $clientKey,
            'key' => $key,
        ]);
        $report->created('notes');
    }

    /**
     * @param  array<string, ClientAddress>  $addresses
     * @param  array<string, mixed>  $data
     */
    private function ensureCommercialCondition(
        User $actor,
        Client $client,
        string $clientKey,
        string $billingAddressKey,
        array $addresses,
        array $data,
        string $createdAt,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
    ): void {
        $registryKey = 'commercial-condition.'.$clientKey;
        $id = $registry->subjectId($registryKey);

        if ($id !== null) {
            if (! ClientCommercialCondition::query()->whereKey($id)->exists()) {
                throw new RuntimeException(sprintf('Les conditions commerciales de démonstration [%s] sont introuvables.', $registryKey));
            }

            $report->skipped('commercial_conditions');

            return;
        }

        if ($client->archived_at !== null) {
            throw new RuntimeException(sprintf('Le client [%s] est archivé : les conditions commerciales ne peuvent pas être créées.', $clientKey));
        }

        $billingAddress = $addresses[$billingAddressKey] ?? null;

        if (! $billingAddress instanceof ClientAddress) {
            throw new LogicException(sprintf('L’adresse de facturation [%s] est introuvable dans le scénario [%s].', $billingAddressKey, $clientKey));
        }

        $condition = DemoSeedClock::at(
            $createdAt,
            fn (): ClientCommercialCondition => app(CreateClientCommercialCondition::class)->handle($actor, $client, $data + [
                'billing_address_id' => (int) $billingAddress->getKey(),
            ]),
        );

        $registry->register($registryKey, 'commercial_condition', (int) $condition->getKey(), ClientCommercialCondition::class, [
            'client_key' => $clientKey,
        ]);
        $report->created('commercial_conditions');
    }

    /**
     * @param  list<string>  $functionKeys
     * @param  array<string, ClientContactFunction>  $functions
     */
    private function assignFunctions(ClientContact $contact, array $functionKeys, array $functions): void
    {
        foreach ($functionKeys as $functionKey) {
            $function = $functions[$functionKey] ?? null;

            if (! $function instanceof ClientContactFunction) {
                throw new LogicException(sprintf('La fonction contact [%s] est introuvable dans le référentiel de démonstration.', $functionKey));
            }

            ClientContactFunctionAssignment::query()->firstOrCreate(
                [
                    'client_contact_id' => $contact->getKey(),
                    'client_contact_function_id' => $function->getKey(),
                ],
                ['is_primary' => true],
            );
        }
    }

    private function archiveContactIfCreated(User $actor, ClientContact $contact, bool $created, string $archivedAt): void
    {
        if (! $created || $contact->archived_at !== null) {
            return;
        }

        DemoSeedClock::at(
            $archivedAt,
            fn (): bool => app(ArchiveClientContact::class)->handle($actor, $contact),
        );
    }

    private function archiveAddressIfCreated(User $actor, ClientAddress $address, bool $created, string $archivedAt): void
    {
        if (! $created || $address->archived_at !== null) {
            return;
        }

        DemoSeedClock::at(
            $archivedAt,
            fn (): bool => app(ArchiveClientAddress::class)->handle($actor, $address),
        );
    }

    private function archiveEstablishmentIfCreated(User $actor, ClientEstablishment $establishment, bool $created, string $archivedAt): void
    {
        if (! $created || $establishment->archived_at !== null) {
            return;
        }

        DemoSeedClock::at(
            $archivedAt,
            fn (): bool => app(ArchiveClientEstablishment::class)->handle($actor, $establishment),
        );
    }

    private function archiveClientIfCreated(User $actor, Client $client, bool $created, string $archivedAt): void
    {
        if (! $created || $client->archived_at !== null) {
            return;
        }

        DemoSeedClock::at(
            $archivedAt,
            fn (): bool => app(ArchiveClient::class)->handle($actor, $client),
        );
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedBatirOuest(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'batir-ouest';
        $createdAt = '2025-09-15 09:00:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Bâtir Ouest Construction', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Bâtir Ouest Construction',
            'trade_name' => 'Bâtir Ouest',
            'legal_form' => 'SAS',
            'share_capital' => '250000.00',
            'ape_code' => '4120A',
            'incorporation_date' => '2012-04-18',
            'website' => 'https://demo-batir-ouest.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Siège social — Nantes', true, $createdAt, $registry, $report);
        $rennes = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'rennes', 'Agence de Rennes', false, $createdAt, $registry, $report);
        $oldAgency = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'old-agency', 'Ancienne agence de Vannes', false, $createdAt, $registry, $report);

        $establishments = [
            'head-office' => $headOffice['establishment'],
            'rennes' => $rennes['establishment'],
            'old-agency' => $oldAgency['establishment'],
        ];

        $this->ensureContact($actor, $clientModel, $clientKey, 'director', ['client_establishment_id' => null], 'M.', 'Yann', 'Le Goff', 'Directeur général', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'yann.le-goff@demo-batir-ouest.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 01', 'is_primary' => true],
        ], ['decision'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureContact($actor, $clientModel, $clientKey, 'works', ['client_establishment_id' => (int) $establishments['rennes']->getKey()], 'Mme', 'Sophie', 'Renard', 'Responsable travaux', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'sophie.renard@demo-batir-ouest.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 02', 'is_primary' => true],
        ], ['works'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureContact($actor, $clientModel, $clientKey, 'admin', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Mme', 'Nadia', 'Perrin', 'Responsable administratif', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'nadia.perrin@demo-batir-ouest.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'fixed', 'value' => '02 00 00 00 03', 'is_primary' => true],
        ], ['administrative'], $contactFunctions, $createdAt, $registry, $report);

        $oldContact = $this->ensureContact($actor, $clientModel, $clientKey, 'old-contact', ['client_establishment_id' => (int) $establishments['old-agency']->getKey()], 'M.', 'Alain', 'Vasseur', 'Ancien conducteur de travaux', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'alain.vasseur@demo-batir-ouest.test', 'is_primary' => true],
        ], ['works'], $contactFunctions, $createdAt, $registry, $report);

        $headOfficeAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Siège social', '12 rue de la Démonstration', '44000', 'Nantes', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $rennesAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'rennes', ['client_establishment_id' => (int) $establishments['rennes']->getKey()], 'Agence de Rennes', '8 avenue des Ateliers Fictifs', '35000', 'Rennes', 'Bretagne', [
            ['type' => 'delivery', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $siteAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'site-nantes', ['client_establishment_id' => null], 'Chantier — Nantes Nord', '45 chemin du Chantier-École', '44300', 'Nantes', 'Pays de la Loire', [
            ['type' => 'site', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $oldAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'old-agency', ['client_establishment_id' => (int) $establishments['old-agency']->getKey()], 'Ancienne agence de Vannes', '3 place des Anciens Ateliers', '56000', 'Vannes', 'Bretagne', [
            ['type' => 'site', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $addresses = [
            'head-office' => $headOfficeAddress['address'],
            'rennes' => $rennesAddress['address'],
            'site-nantes' => $siteAddress['address'],
            'old-agency' => $oldAddress['address'],
        ];

        $this->ensureNote($actor, $clientModel, $clientKey, 'commercial-follow-up', 'Premier contact pour le projet de charpente métallique du nouveau site nantais. Données fictives de démonstration.', '2026-01-12 10:30:00', $registry, $report);
        $this->ensureNote($actor, $clientModel, $clientKey, 'site-visit', 'Visite de chantier : validation des implantations et des réservations de trémie. Compte rendu à transmettre au bureau d’études.', '2026-04-07 15:45:00', $registry, $report);

        $this->ensureCommercialCondition($actor, $clientModel, $clientKey, 'head-office', $addresses, [
            'payment_term_days' => 30,
            'payment_due_rule' => 'invoice_date',
            'payment_method' => 'bank_transfer',
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => 'percentage',
            'discount_value' => '2.00',
            'pricing_category' => 'Grands comptes',
            'currency' => 'EUR',
            'billing_notes' => 'Facturation mensuelle groupée.',
            'commercial_notes' => 'Remise négociée pour volume annuel.',
        ], '2025-10-01 09:00:00', $registry, $report);

        $this->archiveContactIfCreated($actor, $oldContact['contact'], $oldContact['created'], '2026-08-30 10:00:00');
        $this->archiveAddressIfCreated($actor, $oldAddress['address'], $oldAddress['created'], '2026-08-30 10:05:00');
        $this->archiveEstablishmentIfCreated($actor, $oldAgency['establishment'], $oldAgency['created'], '2026-08-30 10:10:00');
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedAtlantiqueMetallerie(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'atlantique-metallerie';
        $createdAt = '2025-10-20 09:30:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Atlantique Métallerie', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Atlantique Métallerie',
            'trade_name' => 'Atlantique Métallerie',
            'legal_form' => 'SAS',
            'share_capital' => '180000.00',
            'ape_code' => '2511Z',
            'incorporation_date' => '2015-06-02',
            'website' => 'https://demo-atlantique-metallerie.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Site industriel — Saint-Nazaire', true, $createdAt, $registry, $report);
        $establishments = ['head-office' => $headOffice['establishment']];

        $this->ensureContact($actor, $clientModel, $clientKey, 'commercial', ['client_establishment_id' => null], 'Mme', 'Élodie', 'Marchand', 'Responsable achats', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'elodie.marchand@demo-atlantique-metallerie.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 05', 'is_primary' => true],
        ], ['commercial'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureContact($actor, $clientModel, $clientKey, 'technical', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'M.', 'Karim', 'Benali', 'Responsable maintenance', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'karim.benali@demo-atlantique-metallerie.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 06', 'is_primary' => true],
        ], ['technical'], $contactFunctions, $createdAt, $registry, $report);

        $headOfficeAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Site industriel', 'Zone Industrielle de la Démonstration', '44600', 'Saint-Nazaire', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $siteAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'site', ['client_establishment_id' => null], 'Atelier de préfabrication', '17 rue des Structures Fictives', '44600', 'Saint-Nazaire', 'Pays de la Loire', [
            ['type' => 'site', 'is_primary' => true],
            ['type' => 'delivery', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'capacity-audit', 'Audit de capacité pour la fabrication de poutres reconstituées. Données fictives.', '2026-02-03 09:15:00', $registry, $report);

        $this->ensureCommercialCondition($actor, $clientModel, $clientKey, 'head-office', [
            'head-office' => $headOfficeAddress['address'],
            'site' => $siteAddress['address'],
        ], [
            'payment_term_days' => 45,
            'payment_due_rule' => 'end_of_month',
            'payment_method' => 'bank_transfer',
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => 'Industrie',
            'currency' => 'EUR',
            'billing_notes' => 'Facturation à la fin du mois.',
            'commercial_notes' => 'Compte industriel à forte volumétrie.',
        ], '2025-11-03 09:00:00', $registry, $report);
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedVilleMontaigu(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'ville-montaigu';
        $createdAt = '2025-11-12 10:00:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Ville de Montaigu-Vendée', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Ville de Montaigu-Vendée',
            'trade_name' => 'Ville de Montaigu-Vendée',
            'legal_form' => 'Collectivité territoriale',
            'ape_code' => '8411Z',
            'website' => 'https://demo-montaigu.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Hôtel de ville — Montaigu-Vendée', true, $createdAt, $registry, $report);
        $establishments = ['head-office' => $headOffice['establishment']];

        $this->ensureContact($actor, $clientModel, $clientKey, 'technical', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'M.', 'Franck', 'Giraud', 'Responsable des services techniques', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'franck.giraud@demo-montaigu.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'fixed', 'value' => '02 00 00 00 07', 'is_primary' => true],
        ], ['technical'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureContact($actor, $clientModel, $clientKey, 'admin', ['client_establishment_id' => null], 'Mme', 'Claire', 'Moreau', 'Gestionnaire administrative', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'claire.moreau@demo-montaigu.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'fixed', 'value' => '02 00 00 00 08', 'is_primary' => true],
        ], ['administrative'], $contactFunctions, $createdAt, $registry, $report);

        $headOfficeAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Hôtel de ville', '1 place de la Démocratie Fictive', '85600', 'Montaigu-Vendée', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $technicalAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'technical', ['client_establishment_id' => null], 'Centre technique municipal', '22 rue des Services Techniques', '85600', 'Montaigu-Vendée', 'Pays de la Loire', [
            ['type' => 'delivery', 'is_primary' => true],
            ['type' => 'site', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'kickoff', 'Réunion de cadrage avec les services techniques pour la passerelle piétonne. Données fictives.', '2026-03-18 14:00:00', $registry, $report);

        $this->ensureCommercialCondition($actor, $clientModel, $clientKey, 'head-office', [
            'head-office' => $headOfficeAddress['address'],
            'technical' => $technicalAddress['address'],
        ], [
            'payment_term_days' => 30,
            'payment_due_rule' => 'invoice_date',
            'payment_method' => 'bank_transfer',
            'late_payment_penalty_rate' => null,
            'recovery_fee_amount' => '40.00',
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => 'Collectivités',
            'currency' => 'EUR',
            'billing_notes' => 'Mandat administratif.',
            'commercial_notes' => 'Marché public à bons de commande.',
        ], '2025-11-20 09:00:00', $registry, $report);
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedIndustrielleBocage(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'industrielle-bocage';
        $createdAt = '2025-12-01 08:45:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Industrielle du Bocage', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Industrielle du Bocage',
            'trade_name' => 'Industrielle du Bocage',
            'legal_form' => 'SAS',
            'share_capital' => '95000.00',
            'ape_code' => '2562Z',
            'incorporation_date' => '2008-09-30',
            'website' => 'https://demo-industrielle-bocage.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Usine du Bocage — Cholet', true, $createdAt, $registry, $report);
        $establishments = ['head-office' => $headOffice['establishment']];

        $this->ensureContact($actor, $clientModel, $clientKey, 'maintenance', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'M.', 'Pascal', 'Rousseau', 'Responsable maintenance', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'pascal.rousseau@demo-industrielle-bocage.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 09', 'is_primary' => true],
        ], ['technical'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureContact($actor, $clientModel, $clientKey, 'purchasing', ['client_establishment_id' => null], 'Mme', 'Valérie', 'Lefèvre', 'Acheteuse industrielle', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'valerie.lefevre@demo-industrielle-bocage.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 10', 'is_primary' => true],
        ], ['commercial'], $contactFunctions, $createdAt, $registry, $report);

        $headOfficeAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Usine du Bocage', 'Zone Industrielle du Bocage Fictif', '49300', 'Cholet', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'maintenance-walkway', 'Demande de chiffrage pour une passerelle de maintenance. Données fictives.', '2026-05-06 11:20:00', $registry, $report);

        $this->ensureCommercialCondition($actor, $clientModel, $clientKey, 'head-office', [
            'head-office' => $headOfficeAddress['address'],
        ], [
            'payment_term_days' => 60,
            'payment_due_rule' => 'end_of_month',
            'payment_method' => 'bank_transfer',
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => 'Industrie',
            'currency' => 'EUR',
            'billing_notes' => 'Facturation à 60 jours fin de mois.',
            'commercial_notes' => 'Compte industriel régional.',
        ], '2025-12-10 09:00:00', $registry, $report);
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedEntrepriseGeneraleLoire(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'entreprise-generale-loire';
        $createdAt = '2026-01-08 09:15:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Entreprise Générale Loire', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Entreprise Générale Loire',
            'trade_name' => 'EGL',
            'legal_form' => 'SAS',
            'share_capital' => '120000.00',
            'ape_code' => '4120A',
            'incorporation_date' => '2010-02-11',
            'website' => 'https://demo-egl.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Siège — Angers', true, $createdAt, $registry, $report);
        $cholet = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'cholet', 'Agence de Cholet', false, $createdAt, $registry, $report);
        $establishments = [
            'head-office' => $headOffice['establishment'],
            'cholet' => $cholet['establishment'],
        ];

        $this->ensureContact($actor, $clientModel, $clientKey, 'director', ['client_establishment_id' => null], 'M.', 'Hugo', 'Bertrand', 'Président', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'hugo.bertrand@demo-egl.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 11', 'is_primary' => true],
        ], ['decision'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureContact($actor, $clientModel, $clientKey, 'works', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Mme', 'Amandine', 'Chevalier', 'Conductrice de travaux', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'amandine.chevalier@demo-egl.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 12', 'is_primary' => true],
        ], ['works'], $contactFunctions, $createdAt, $registry, $report);

        $headOfficeAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Siège d’Angers', '5 boulevard des Entreprises Fictives', '49000', 'Angers', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $choletAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'cholet', ['client_establishment_id' => (int) $establishments['cholet']->getKey()], 'Agence de Cholet', '9 rue des Petits Chantiers', '49300', 'Cholet', 'Pays de la Loire', [
            ['type' => 'delivery', 'is_primary' => true],
            ['type' => 'site', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'school-project', 'Point d’avancement sur le lot métallerie du groupe scolaire. Données fictives.', '2026-06-09 16:10:00', $registry, $report);

        $this->ensureCommercialCondition($actor, $clientModel, $clientKey, 'head-office', [
            'head-office' => $headOfficeAddress['address'],
            'cholet' => $choletAddress['address'],
        ], [
            'payment_term_days' => 30,
            'payment_due_rule' => 'invoice_date',
            'payment_method' => 'check',
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => 'percentage',
            'discount_value' => '1.50',
            'pricing_category' => 'BTP',
            'currency' => 'EUR',
            'billing_notes' => 'Règlement par chèque à 30 jours.',
            'commercial_notes' => 'Partenaire entreprise générale.',
        ], '2026-01-15 09:00:00', $registry, $report);
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedChantiersNavalsEstuaire(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'chantiers-navals-estuaire';
        $createdAt = '2026-02-14 08:00:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Chantiers Navals de l’Estuaire', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Chantiers Navals de l’Estuaire',
            'trade_name' => 'CNE',
            'legal_form' => 'SAS',
            'share_capital' => '400000.00',
            'ape_code' => '3011Z',
            'incorporation_date' => '2005-05-19',
            'website' => 'https://demo-cne.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Chantier naval — Saint-Nazaire', true, $createdAt, $registry, $report);
        $establishments = ['head-office' => $headOffice['establishment']];

        $this->ensureContact($actor, $clientModel, $clientKey, 'procurement', ['client_establishment_id' => null], 'Mme', 'Isabelle', 'Fontaine', 'Responsable achats', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'isabelle.fontaine@demo-cne.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 13', 'is_primary' => true],
        ], ['commercial'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureContact($actor, $clientModel, $clientKey, 'technical', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'M.', 'Olivier', 'Garnier', 'Ingénieur structures', false, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'olivier.garnier@demo-cne.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 14', 'is_primary' => true],
        ], ['technical'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Bassin de la Démonstration', '10 quai des Navires Fictifs', '44600', 'Saint-Nazaire', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'access-walkway', 'Étude de faisabilité pour une passerelle d’accès au bassin. Données fictives.', '2026-07-16 08:45:00', $registry, $report);
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedSciHallesMaine(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'sci-halles-maine';
        $createdAt = '2026-03-02 11:00:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] SCI Les Halles de la Maine', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] SCI Les Halles de la Maine',
            'trade_name' => 'Les Halles de la Maine',
            'legal_form' => 'SCI',
            'share_capital' => '50000.00',
            'ape_code' => '6810Z',
            'incorporation_date' => '2018-10-01',
            'website' => 'https://demo-sci-halles.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Siège — Angers', true, $createdAt, $registry, $report);
        $establishments = ['head-office' => $headOffice['establishment']];

        $this->ensureContact($actor, $clientModel, $clientKey, 'manager', ['client_establishment_id' => null], 'M.', 'Julien', 'Masson', 'Gérant', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'julien.masson@demo-sci-halles.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 15', 'is_primary' => true],
        ], ['decision'], $contactFunctions, $createdAt, $registry, $report);

        $headOfficeAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Siège de la SCI', '12 rue de la Promotion Fictive', '49000', 'Angers', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'renovation-estimate', 'Projet de rénovation des halles : première estimation. Données fictives.', '2026-09-02 13:30:00', $registry, $report);

        $this->ensureCommercialCondition($actor, $clientModel, $clientKey, 'head-office', [
            'head-office' => $headOfficeAddress['address'],
        ], [
            'payment_term_days' => 30,
            'payment_due_rule' => 'invoice_date',
            'payment_method' => 'bank_transfer',
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => 'Promotion',
            'currency' => 'EUR',
            'billing_notes' => 'Facturation par opération.',
            'commercial_notes' => 'Projet de promotion immobilière.',
        ], '2026-03-10 09:00:00', $registry, $report);
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedCamilleDupont(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'camille-dupont';
        $createdAt = '2026-04-10 14:00:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Camille Dupont', $createdAt, [
            'type' => 'individual',
            'title' => 'Mme',
            'first_name' => 'Camille',
            'last_name' => 'Dupont (DÉMO)',
        ], $registry, $report);
        $clientModel = $client['client'];

        $this->ensureContact($actor, $clientModel, $clientKey, 'self', ['client_establishment_id' => null], 'Mme', 'Camille', 'Dupont (DÉMO)', 'Particulier', true, [
            ['channel' => 'email', 'type' => 'personal', 'value' => 'camille.dupont@demo-particulier.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 16', 'is_primary' => true],
        ], ['decision'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureAddress($actor, $clientModel, $clientKey, 'home', ['client_establishment_id' => null], 'Maison individuelle', '4 allée des Particuliers Fictifs', '85000', 'La Roche-sur-Yon', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'pergola-request', 'Demande de devis pour une pergola métallique. Données fictives.', '2026-10-14 18:00:00', $registry, $report);
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedAncienneStructureVendeenne(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'ancienne-structure-vendeenne';
        $createdAt = '2025-11-05 10:00:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Ancienne Structure Vendéenne', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Ancienne Structure Vendéenne',
            'trade_name' => 'ASV',
            'legal_form' => 'SARL',
            'share_capital' => '30000.00',
            'ape_code' => '4120A',
            'incorporation_date' => '2001-01-15',
        ], $registry, $report);
        $clientModel = $client['client'];

        $headOffice = $this->ensureEstablishment($actor, $clientModel, $clientKey, 'head-office', 'Ancien siège — La Roche-sur-Yon', true, $createdAt, $registry, $report);
        $establishments = ['head-office' => $headOffice['establishment']];

        $this->ensureContact($actor, $clientModel, $clientKey, 'manager', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'M.', 'Gérard', 'Lucas', 'Gérant', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'gerard.lucas@demo-ancienne-structure.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 17', 'is_primary' => true],
        ], ['decision'], $contactFunctions, $createdAt, $registry, $report);

        $headOfficeAddress = $this->ensureAddress($actor, $clientModel, $clientKey, 'head-office', ['client_establishment_id' => (int) $establishments['head-office']->getKey()], 'Ancien siège', '7 rue des Sociétés Anciennes', '85000', 'La Roche-sur-Yon', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'archived-client', 'Client archivé pour la démonstration : activité reprise par un autre groupe. Données fictives.', '2026-11-05 10:00:00', $registry, $report);

        $this->ensureCommercialCondition($actor, $clientModel, $clientKey, 'head-office', [
            'head-office' => $headOfficeAddress['address'],
        ], [
            'payment_term_days' => 45,
            'payment_due_rule' => 'end_of_month',
            'payment_method' => 'bank_transfer',
            'late_payment_penalty_rate' => '10.50',
            'recovery_fee_amount' => '40.00',
            'discount_type' => null,
            'discount_value' => null,
            'pricing_category' => 'Anciens comptes',
            'currency' => 'EUR',
            'billing_notes' => 'Ancien compte conservé pour l’historique.',
            'commercial_notes' => 'Client archivé de démonstration.',
        ], '2025-11-12 09:00:00', $registry, $report);

        $this->archiveClientIfCreated($actor, $clientModel, $client['created'], '2026-11-20 16:30:00');
    }

    /**
     * @param  array<string, ClientAddressType>  $addressTypes
     * @param  array<string, ClientContactFunction>  $contactFunctions
     */
    private function seedAtelierMarais(
        User $actor,
        DemoSeedRegistry $registry,
        DemoSeedReport $report,
        array $addressTypes,
        array $contactFunctions,
    ): void {
        $clientKey = 'atelier-marais';
        $createdAt = '2026-05-18 09:00:00';

        $client = $this->ensureClient($actor, $clientKey, '[DÉMO] Atelier du Marais', $createdAt, [
            'type' => 'company',
            'legal_name' => '[DÉMO] Atelier du Marais',
            'trade_name' => 'Atelier du Marais',
            'legal_form' => 'SAS',
            'share_capital' => '20000.00',
            'ape_code' => '2511Z',
            'incorporation_date' => '2019-03-12',
            'website' => 'https://demo-atelier-marais.example.test',
        ], $registry, $report);
        $clientModel = $client['client'];

        $this->ensureContact($actor, $clientModel, $clientKey, 'owner', ['client_establishment_id' => null], 'M.', 'Mathieu', 'Renaud', 'Dirigeant', true, [
            ['channel' => 'email', 'type' => 'professional', 'value' => 'mathieu.renaud@demo-atelier-marais.test', 'is_primary' => true],
            ['channel' => 'phone', 'type' => 'mobile', 'value' => '06 00 00 00 18', 'is_primary' => true],
        ], ['decision'], $contactFunctions, $createdAt, $registry, $report);

        $this->ensureAddress($actor, $clientModel, $clientKey, 'workshop', ['client_establishment_id' => null], 'Atelier', '6 rue des Artisans Fictifs', '85300', 'Challans', 'Pays de la Loire', [
            ['type' => 'headquarters', 'is_primary' => true],
            ['type' => 'billing', 'is_primary' => true],
        ], $addressTypes, $createdAt, $registry, $report);

        $this->ensureNote($actor, $clientModel, $clientKey, 'guardrails-request', 'Demande de renfort pour une série de garde-corps. Données fictives.', '2026-11-02 09:30:00', $registry, $report);
    }
}
