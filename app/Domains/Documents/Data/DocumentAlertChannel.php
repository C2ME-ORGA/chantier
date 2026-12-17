<?php

namespace App\Domains\Documents\Data;

/**
 * Canal de diffusion d'une alerte documentaire.
 */
enum DocumentAlertChannel: string
{
    case InApp = 'in_app';
    case Email = 'email';

    public function notificationChannel(): string
    {
        return match ($this) {
            self::InApp => 'database',
            self::Email => 'mail',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::InApp => 'Notification interne',
            self::Email => 'E-mail',
        };
    }
}
