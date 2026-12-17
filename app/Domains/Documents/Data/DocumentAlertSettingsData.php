<?php

namespace App\Domains\Documents\Data;

/**
 * Configuration globale des alertes documentaires.
 *
 * Les trois seuils de prévenance avant expiration sont ordonnés du plus
 * lointain au plus proche et doivent respecter strictement
 * `Délai 1 > Délai 2 > Délai 3`, qu'ils soient activés ou non. Cette règle
 * est vérifiée dans la couche métier par `UpdateDocumentAlertSettings`.
 */
final readonly class DocumentAlertSettingsData
{
    /**
     * @param  list<DocumentAlertRuleData>  $beforeExpirationRules  Trois seuils strictement décroissants, du plus lointain au plus proche.
     * @param  list<int>  $recipientIds
     */
    public function __construct(
        public bool $isEnabled,
        public bool $inAppNotificationsEnabled,
        public bool $emailNotificationsEnabled,
        public array $beforeExpirationRules,
        public bool $onExpirationEnabled,
        public bool $afterExpirationEnabled,
        public array $recipientIds,
    ) {}

    public static function defaults(): self
    {
        return new self(
            isEnabled: true,
            inAppNotificationsEnabled: true,
            emailNotificationsEnabled: true,
            beforeExpirationRules: [
                new DocumentAlertRuleData(daysBefore: 30, isEnabled: true),
                new DocumentAlertRuleData(daysBefore: 15, isEnabled: true),
                new DocumentAlertRuleData(daysBefore: 7, isEnabled: true),
            ],
            onExpirationEnabled: true,
            afterExpirationEnabled: true,
            recipientIds: [],
        );
    }
}
