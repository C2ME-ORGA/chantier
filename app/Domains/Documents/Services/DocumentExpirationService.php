<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentExpirationState;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Normalisation et calcul centralisés de l'échéance documentaire.
 *
 * Les dates sont des jours civils dans le fuseau applicatif. La fenêtre
 * « Arrive à échéance » couvre aujourd'hui jusqu'à J+30 inclus ; J+31 est
 * encore valide.
 */
final class DocumentExpirationService
{
    public const DUE_SOON_DAYS = 30;

    public function parseDate(mixed $value, string $field = 'expires_at'): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        $timezone = $this->timezone();

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)
                ->setTimezone($timezone)
                ->startOfDay();
        }

        if (! is_string($value)) {
            throw $this->invalidDate($field);
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw $this->invalidDate($field);
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        } catch (Throwable) {
            throw $this->invalidDate($field);
        }

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            throw $this->invalidDate($field);
        }

        return $date->startOfDay();
    }

    public function today(?DateTimeInterface $reference = null): CarbonImmutable
    {
        $timezone = $this->timezone();

        return ($reference === null
            ? CarbonImmutable::now($timezone)
            : CarbonImmutable::instance($reference)->setTimezone($timezone))
            ->startOfDay();
    }

    public function dueSoonLimit(CarbonImmutable $today): CarbonImmutable
    {
        return $today->addDays(self::DUE_SOON_DAYS);
    }

    /**
     * Nombre de jours calendaires entre deux dates, sans effet des heures ni
     * des changements d'heure : positif si `$to` est après `$from`.
     */
    public function calendarDaysBetween(DateTimeInterface $from, DateTimeInterface $to): int
    {
        $fromDate = CarbonImmutable::createFromFormat('!Y-m-d', $this->today($from)->toDateString(), 'UTC');
        $toDate = CarbonImmutable::createFromFormat('!Y-m-d', $this->today($to)->toDateString(), 'UTC');

        if (! $fromDate instanceof CarbonImmutable || ! $toDate instanceof CarbonImmutable) {
            return 0;
        }

        return (int) $fromDate->diffInDays($toDate, false);
    }

    public function stateFor(?DateTimeInterface $expiresAt, ?DateTimeInterface $reference = null): DocumentExpirationState
    {
        if ($expiresAt === null) {
            return DocumentExpirationState::None;
        }

        $today = $this->today($reference);
        $expirationDate = CarbonImmutable::instance($expiresAt)
            ->setTimezone($this->timezone())
            ->startOfDay();

        if ($expirationDate->lt($today)) {
            return DocumentExpirationState::Expired;
        }

        if ($expirationDate->lte($this->dueSoonLimit($today))) {
            return DocumentExpirationState::DueSoon;
        }

        return DocumentExpirationState::Valid;
    }

    private function timezone(): string
    {
        $timezone = config('app.timezone', 'UTC');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }

    private function invalidDate(string $field): ValidationException
    {
        $label = $field === 'issued_at' ? 'La date d’émission' : 'La date d’expiration';

        return ValidationException::withMessages([
            $field => $label.' doit être une date valide au format AAAA-MM-JJ.',
        ]);
    }
}
