<?php

namespace App\Filament\Pages\Clients;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;

/**
 * Présentations communes du référentiel Clients.
 *
 * Ce helper ne réalise aucune requête et ne modifie aucune donnée : il reçoit
 * des modèles déjà chargés et retourne des libellés prêts pour l'affichage.
 */
final class ClientDossierPresenter
{
    public static function displayName(Client $client): string
    {
        if ($client->type === 'company') {
            $legalName = trim((string) $client->companyDetails?->legal_name);

            if ($legalName !== '') {
                return $legalName;
            }

            $tradeName = trim((string) $client->companyDetails?->trade_name);

            if ($tradeName !== '') {
                return $tradeName;
            }

            return (string) $client->reference;
        }

        $details = $client->individualDetails;
        $name = trim(sprintf(
            '%s %s',
            (string) ($details->first_name ?? ''),
            (string) ($details->last_name ?? ''),
        ));

        return $name !== '' ? $name : (string) $client->reference;
    }

    public static function listDisplayName(Client $client): string
    {
        if ($client->type === 'company') {
            return trim((string) $client->companyDetails?->legal_name)
                ?: (trim((string) $client->companyDetails?->trade_name) ?: 'Entreprise sans nom');
        }

        return trim(sprintf(
            '%s %s',
            (string) ($client->individualDetails->first_name ?? ''),
            (string) ($client->individualDetails->last_name ?? ''),
        ));
    }

    public static function tradeName(Client $client): ?string
    {
        if ($client->type !== 'company') {
            return null;
        }

        $tradeName = trim((string) $client->companyDetails?->trade_name);

        if ($tradeName === '' || $tradeName === self::displayName($client)) {
            return null;
        }

        return $tradeName;
    }

    public static function typeLabel(?string $type): string
    {
        return match ($type) {
            'company' => 'Entreprise',
            'individual' => 'Particulier',
            default => 'Non défini',
        };
    }

    public static function typeColor(?string $type): string
    {
        return match ($type) {
            'company' => 'info',
            'individual' => 'neutral',
            default => 'neutral',
        };
    }

    public static function statusLabel(Client $client): string
    {
        return $client->archived_at === null ? 'Actif' : 'Archivé';
    }

    public static function statusColor(Client $client): string
    {
        return $client->archived_at === null ? 'success' : 'warning';
    }

    public static function websiteUrl(?string $website): ?string
    {
        if (! is_string($website) || filter_var($website, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($website, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $website : null;
    }

    /**
     * @return list<string>
     */
    public static function addressLines(ClientAddress $address): array
    {
        $lines = [];

        foreach ([$address->line_1, $address->line_2, $address->line_3] as $line) {
            if (is_string($line) && trim($line) !== '') {
                $lines[] = trim($line);
            }
        }

        $cityLine = trim(sprintf(
            '%s %s',
            (string) $address->postal_code,
            (string) $address->city,
        ));

        if ($cityLine !== '') {
            $lines[] = $cityLine;
        }

        if (trim((string) $address->country) !== '') {
            $lines[] = trim((string) $address->country);
        }

        return $lines;
    }

    public static function contactDisplayName(ClientContact $contact): string
    {
        $parts = array_values(array_filter([
            trim((string) $contact->title),
            trim((string) $contact->first_name),
            trim((string) $contact->last_name),
        ], static fn (string $part): bool => $part !== ''));

        return $parts === [] ? 'Contact sans nom' : implode(' ', $parts);
    }

    public static function paymentMethodLabel(?string $method): string
    {
        $value = trim((string) $method);

        if ($value === '') {
            return 'Non renseigné';
        }

        return match (strtolower($value)) {
            'bank_transfer', 'transfer', 'wire_transfer' => 'Virement',
            'check', 'cheque' => 'Chèque',
            'card', 'credit_card' => 'Carte bancaire',
            'cash' => 'Espèces',
            'direct_debit' => 'Prélèvement',
            'bill_of_exchange' => 'Traite',
            default => $value,
        };
    }

    public static function contactMethodLabel(string $channel): string
    {
        return match ($channel) {
            'email' => 'E-mail',
            'phone' => 'Téléphone',
            'fax' => 'Fax',
            'website' => 'Site internet',
            'other' => 'Autre',
            default => 'Coordonnée',
        };
    }

    public static function contactMethodUrl(ClientContactMethod $method): ?string
    {
        $value = trim((string) $method->value);

        if ($value === '') {
            return null;
        }

        return match ($method->channel) {
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false
                ? 'mailto:'.$value
                : null,
            'phone', 'fax' => self::phoneUrl($value),
            'website' => self::websiteUrl($value),
            default => null,
        };
    }

    private static function phoneUrl(string $value): ?string
    {
        $normalized = preg_replace('/[^0-9+]/', '', $value);

        if (! is_string($normalized) || $normalized === '' || $normalized === '+') {
            return null;
        }

        return 'tel:'.$normalized;
    }
}
