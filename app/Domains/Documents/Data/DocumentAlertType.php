<?php

namespace App\Domains\Documents\Data;

/**
 * Types d'alerte d'échéance documentaire.
 */
enum DocumentAlertType: string
{
    case BeforeExpiration = 'before_expiration';
    case OnExpiration = 'on_expiration';
    case AfterExpiration = 'after_expiration';
}
