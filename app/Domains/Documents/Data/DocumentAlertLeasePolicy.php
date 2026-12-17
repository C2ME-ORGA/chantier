<?php

namespace App\Domains\Documents\Data;

/**
 * Politique commune de durée de bail et de verrous du traitement des alertes.
 *
 * Le bail d'une émission et le verrou global de la commande partagent la même
 * durée de référence. Le verrou de la commande est renouvelé pendant le
 * traitement ; le verrou du scheduler est volontairement plus long afin de
 * couvrir une éventuelle perte de renouvellement du verrou de commande.
 */
final class DocumentAlertLeasePolicy
{
    public const LEASE_DURATION_MINUTES = 15;

    public const COMMAND_LOCK_TTL_SECONDS = self::LEASE_DURATION_MINUTES * 60;

    public const SCHEDULER_OVERLAP_TTL_MINUTES = self::LEASE_DURATION_MINUTES * 2;
}
