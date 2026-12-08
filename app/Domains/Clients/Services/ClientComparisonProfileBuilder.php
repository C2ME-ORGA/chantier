<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientComparisonAddress;
use App\Domains\Clients\Data\ClientComparisonContact;
use App\Domains\Clients\Data\ClientComparisonContactMethod;
use App\Domains\Clients\Data\ClientComparisonEstablishment;
use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Normalizers\AddressNormalizer;
use App\Domains\Clients\Normalizers\CompanyNameNormalizer;
use App\Domains\Clients\Normalizers\EmailNormalizer;
use App\Domains\Clients\Normalizers\PhoneNormalizer;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use App\Domains\Clients\Normalizers\VatNumberNormalizer;
use InvalidArgumentException;

/**
 * Builds a read-only comparison profile from the persisted client aggregate.
 *
 * Original model attributes are never changed. Relations are reloaded on a
 * separate model instance. The active mode applies the default archive scopes;
 * the archives mode explicitly includes archived child records. Merged clients
 * are never comparable, in either mode.
 *
 * This component does not authorize access. The caller must check
 * `clients.archives.view` before requesting the archives mode.
 */
final class ClientComparisonProfileBuilder
{
    public function __construct(
        private readonly CompanyNameNormalizer $companyNameNormalizer,
        private readonly AddressNormalizer $addressNormalizer,
        private readonly SirenNormalizer $sirenNormalizer,
        private readonly SiretNormalizer $siretNormalizer,
        private readonly VatNumberNormalizer $vatNumberNormalizer,
        private readonly EmailNormalizer $emailNormalizer,
        private readonly PhoneNormalizer $phoneNormalizer,
    ) {}

    public function build(Client $client, ClientComparisonMode $mode = ClientComparisonMode::Active): ClientComparisonProfile
    {
        $loaded = $this->loadClient($client, $mode);

        if (! $loaded instanceof Client) {
            throw new InvalidArgumentException('Le client à comparer est introuvable.');
        }

        if ($this->isMerged($loaded)) {
            throw new InvalidArgumentException('Un client fusionné ne peut pas être comparé.');
        }

        if (! $mode->includesArchived() && $loaded->archived_at !== null) {
            throw new InvalidArgumentException('Un client archivé ne peut pas être comparé en mode actif.');
        }

        $company = $loaded->companyDetails;
        $individual = $loaded->individualDetails;
        $legalName = $company?->legal_name;
        $tradeName = $company?->trade_name;
        $firstName = $individual?->first_name;
        $lastName = $individual?->last_name;
        $addresses = $loaded->allAddresses
            ->merge($loaded->establishments->flatMap(
                fn (ClientEstablishment $establishment) => $establishment->addresses,
            ))
            ->unique(fn (ClientAddress $address): int => (int) $address->getKey())
            ->values();
        $contacts = $loaded->allContacts
            ->merge($loaded->establishments->flatMap(
                fn (ClientEstablishment $establishment) => $establishment->contacts,
            ))
            ->unique(fn (ClientContact $contact): int => (int) $contact->getKey())
            ->values();

        return new ClientComparisonProfile(
            clientId: (int) $loaded->getKey(),
            clientType: (string) $loaded->type,
            reference: (string) $loaded->reference,
            archived: $loaded->archived_at !== null,
            merged: false,
            mergedIntoClientId: null,
            legalName: $this->originalStringOrNull($legalName),
            legalNameNormalized: $this->normalizeName($legalName),
            legalNameWithoutLegalForm: $legalName === null ? null : $this->stringOrNull(
                $this->companyNameNormalizer->normalizeWithoutLegalForm($legalName),
            ),
            tradeName: $this->originalStringOrNull($tradeName),
            tradeNameNormalized: $this->normalizeName($tradeName),
            legalForm: $this->originalStringOrNull($company?->legal_form),
            siren: $this->originalStringOrNull($company?->siren),
            normalizedSiren: $this->normalizeIdentifier($company?->siren, $this->sirenNormalizer->normalize(...)),
            vatNumber: $this->originalStringOrNull($company?->vat_number),
            normalizedVatNumber: $this->normalizeIdentifier($company?->vat_number, $this->vatNumberNormalizer->normalize(...)),
            website: $this->originalStringOrNull($company?->website),
            firstName: $this->originalStringOrNull($firstName),
            firstNameNormalized: $this->normalizeName($firstName),
            lastName: $this->originalStringOrNull($lastName),
            lastNameNormalized: $this->normalizeName($lastName),
            establishments: array_values($loaded->establishments
                ->map(fn (ClientEstablishment $establishment): ClientComparisonEstablishment => new ClientComparisonEstablishment(
                    establishmentId: (int) $establishment->getKey(),
                    name: $this->originalStringOrNull($establishment->name),
                    normalizedName: $this->normalizeName($establishment->name),
                    siret: $this->originalStringOrNull($establishment->siret),
                    normalizedSiret: $this->normalizeIdentifier($establishment->siret, $this->siretNormalizer->normalize(...)),
                ))
                ->all()),
            addresses: array_values($addresses
                ->map(fn (ClientAddress $address): ClientComparisonAddress => new ClientComparisonAddress(
                    addressId: (int) $address->getKey(),
                    line1: $this->originalStringOrNull($address->line_1) ?? '',
                    line1Normalized: $this->addressNormalizer->normalizeLine((string) $address->line_1),
                    postalCode: $this->originalStringOrNull($address->postal_code),
                    postalCodeNormalized: $this->addressNormalizer->normalizePostalCode($address->postal_code),
                    city: $this->originalStringOrNull($address->city),
                    cityNormalized: $this->addressNormalizer->normalizeCity($address->city),
                    countryCode: $this->originalStringOrNull($address->country_code),
                    countryCodeNormalized: $this->addressNormalizer->normalizeCountryCode($address->country_code),
                    country: $this->originalStringOrNull($address->country),
                    countryNormalized: $this->addressNormalizer->normalizeCountry($address->country),
                    ownerType: $this->ownerType($address->client_id, $address->client_establishment_id),
                    ownerId: $this->ownerId($address->client_id, $address->client_establishment_id),
                ))
                ->all()),
            contacts: array_values($contacts
                ->map(fn (ClientContact $contact): ClientComparisonContact => $this->buildContact($contact))
                ->all()),
        );
    }

    /**
     * Builds an in-memory profile for unsaved creation-form data.
     *
     * No identifier is assigned to persisted records: the draft uses client id
     * 0 so it can be compared without writing anything to the database.
     *
     * @param  array<string, mixed>  $data
     */
    public function buildFromInput(array $data): ClientComparisonProfile
    {
        $type = $data['type'] ?? null;

        if (! is_string($type) || ! in_array($type, ['company', 'individual'], true)) {
            throw new InvalidArgumentException('Le type de client saisi est invalide.');
        }

        $legalName = $this->stringOrNull($data['legal_name'] ?? null);
        $tradeName = $this->stringOrNull($data['trade_name'] ?? null);
        $firstName = $this->stringOrNull($data['first_name'] ?? null);
        $lastName = $this->stringOrNull($data['last_name'] ?? null);

        return new ClientComparisonProfile(
            clientId: 0,
            clientType: $type,
            reference: 'BROUILLON',
            archived: false,
            merged: false,
            mergedIntoClientId: null,
            legalName: $legalName,
            legalNameNormalized: $this->normalizeName($legalName),
            legalNameWithoutLegalForm: $legalName === null ? null : $this->stringOrNull(
                $this->companyNameNormalizer->normalizeWithoutLegalForm($legalName),
            ),
            tradeName: $tradeName,
            tradeNameNormalized: $this->normalizeName($tradeName),
            legalForm: $this->stringOrNull($data['legal_form'] ?? null),
            siren: $this->stringOrNull($data['siren'] ?? null),
            normalizedSiren: $this->normalizeIdentifier($this->stringOrNull($data['siren'] ?? null), $this->sirenNormalizer->normalize(...)),
            vatNumber: $this->stringOrNull($data['vat_number'] ?? null),
            normalizedVatNumber: $this->normalizeIdentifier($this->stringOrNull($data['vat_number'] ?? null), $this->vatNumberNormalizer->normalize(...)),
            website: $this->stringOrNull($data['website'] ?? null),
            firstName: $firstName,
            firstNameNormalized: $this->normalizeName($firstName),
            lastName: $lastName,
            lastNameNormalized: $this->normalizeName($lastName),
            establishments: [],
            addresses: [],
            contacts: [],
        );
    }

    private function loadClient(Client $client, ClientComparisonMode $mode): ?Client
    {
        $relations = $mode->includesArchived()
            ? [
                'companyDetails',
                'individualDetails',
                'establishments' => fn ($query) => $query->withArchived(),
                'establishments.contacts' => fn ($query) => $query->withArchived(),
                'establishments.contacts.methods' => fn ($query) => $query->withArchived(),
                'establishments.addresses' => fn ($query) => $query->withArchived(),
                'allContacts' => fn ($query) => $query->withArchived(),
                'allContacts.methods' => fn ($query) => $query->withArchived(),
                'allAddresses' => fn ($query) => $query->withArchived(),
            ]
            : [
                'companyDetails',
                'individualDetails',
                'establishments.contacts.methods',
                'establishments.addresses',
                'allContacts.methods',
                'allAddresses',
            ];

        return Client::withArchived()
            ->with($relations)
            ->whereKey($client->getKey())
            ->first();
    }

    private function buildContact(ClientContact $contact): ClientComparisonContact
    {
        $methods = array_values($contact->methods
            ->map(fn (ClientContactMethod $method): ClientComparisonContactMethod => new ClientComparisonContactMethod(
                contactMethodId: (int) $method->getKey(),
                channel: mb_strtolower(trim((string) $method->channel)),
                type: $this->originalStringOrNull($method->type),
                value: (string) $method->value,
                normalizedValue: $this->normalizeContactMethodValue(
                    mb_strtolower(trim((string) $method->channel)),
                    (string) $method->value,
                ),
            ))
            ->all());

        $fullName = trim(sprintf('%s %s', (string) ($contact->first_name ?? ''), (string) ($contact->last_name ?? '')));

        return new ClientComparisonContact(
            contactId: (int) $contact->getKey(),
            firstName: $this->originalStringOrNull($contact->first_name),
            lastName: $this->originalStringOrNull($contact->last_name),
            normalizedFullName: $this->companyNameNormalizer->normalize($fullName),
            ownerType: $this->ownerType($contact->client_id, $contact->client_establishment_id),
            ownerId: $this->ownerId($contact->client_id, $contact->client_establishment_id),
            methods: $methods,
        );
    }

    private function normalizeContactMethodValue(string $channel, string $value): ?string
    {
        $normalized = match ($channel) {
            'email' => $this->emailNormalizer->normalize($value),
            'phone' => $this->phoneNormalizer->normalize($value),
            default => null,
        };

        return $normalized === null || $normalized === '' ? null : $normalized;
    }

    private function normalizeName(?string $value): ?string
    {
        $value = $this->stringOrNull($value);

        return $value === null ? null : $this->companyNameNormalizer->normalize($value);
    }

    /**
     * @param  callable(string): string  $normalizer
     */
    private function normalizeIdentifier(?string $value, callable $normalizer): ?string
    {
        $value = $this->stringOrNull($value);

        if ($value === null) {
            return null;
        }

        try {
            return $normalizer($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function isMerged(Client $client): bool
    {
        return $client->merged_into_client_id !== null || $client->merged_at !== null;
    }

    private function ownerType(mixed $clientId, mixed $establishmentId): ?string
    {
        if ($clientId !== null) {
            return 'client';
        }

        return $establishmentId === null ? null : 'establishment';
    }

    private function ownerId(mixed $clientId, mixed $establishmentId): ?int
    {
        if ($clientId !== null) {
            return (int) $clientId;
        }

        return $establishmentId === null ? null : (int) $establishmentId;
    }

    private function originalStringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
