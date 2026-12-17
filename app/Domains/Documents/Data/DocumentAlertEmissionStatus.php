<?php

namespace App\Domains\Documents\Data;

/**
 * État de traitement d'une émission d'alerte documentaire.
 */
enum DocumentAlertEmissionStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Sent = 'sent';
    case Failed = 'failed';

    public function isTerminal(): bool
    {
        return $this === self::Sent;
    }
}
