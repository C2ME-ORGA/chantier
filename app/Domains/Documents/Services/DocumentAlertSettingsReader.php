<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\DocumentAlertRule;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lecture de la configuration des alertes documentaires.
 *
 * `read()` vérifie l'autorisation d'administration. `forDate()` reste interne
 * au domaine et résout l'instantané applicable à une date donnée, ce dont le
 * futur traitement planifié aura besoin.
 */
final class DocumentAlertSettingsReader
{
    private const PERMISSION = 'documents.alerts.manage';

    public function __construct(
        private readonly DocumentExpirationService $expiration,
    ) {}

    public function read(User $actor): DocumentAlertSettingsData
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les alertes documentaires.');
        }

        return $this->forDate($this->expiration->today());
    }

    public function forDate(DateTimeInterface $date): DocumentAlertSettingsData
    {
        $setting = DocumentAlertSetting::query()
            ->where('scope_key', DocumentAlertSetting::GLOBAL_SCOPE_KEY)
            ->where('effective_from', '<=', $this->expiration->today($date)->toDateString())
            ->with([
                'rules' => static fn (HasMany $query) => $query->orderBy('slot')->orderBy('id'),
                'recipients' => static fn (BelongsToMany $query) => $query->orderBy('users.id'),
            ])
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if (! $setting instanceof DocumentAlertSetting) {
            return DocumentAlertSettingsData::defaults();
        }

        return $this->hydrate($setting);
    }

    private function hydrate(DocumentAlertSetting $setting): DocumentAlertSettingsData
    {
        $rules = $setting->rules->keyBy(
            static fn (DocumentAlertRule $rule): string => $rule->alert_type->value.'|'.$rule->slot,
        );

        $defaultDays = [1 => 30, 2 => 15, 3 => 7];
        $beforeRules = [];

        foreach ($defaultDays as $slot => $fallbackDays) {
            $rule = $rules->get(DocumentAlertType::BeforeExpiration->value.'|'.$slot);

            if ($rule instanceof DocumentAlertRule) {
                $beforeRules[] = new DocumentAlertRuleData(
                    daysBefore: (int) ($rule->days_before ?? $fallbackDays),
                    isEnabled: (bool) $rule->is_enabled,
                );

                continue;
            }

            $beforeRules[] = new DocumentAlertRuleData(
                daysBefore: $fallbackDays,
                isEnabled: true,
            );
        }

        $onExpiration = $rules->get(DocumentAlertType::OnExpiration->value.'|1');
        $afterExpiration = $rules->get(DocumentAlertType::AfterExpiration->value.'|1');
        $recipientIds = [];

        foreach ($setting->recipients as $recipient) {
            $recipientIds[] = (int) $recipient->getKey();
        }

        return new DocumentAlertSettingsData(
            isEnabled: (bool) $setting->is_enabled,
            inAppNotificationsEnabled: (bool) $setting->in_app_notifications_enabled,
            emailNotificationsEnabled: (bool) $setting->email_notifications_enabled,
            beforeExpirationRules: $beforeRules,
            onExpirationEnabled: $onExpiration instanceof DocumentAlertRule ? (bool) $onExpiration->is_enabled : true,
            afterExpirationEnabled: $afterExpiration instanceof DocumentAlertRule ? (bool) $afterExpiration->is_enabled : true,
            recipientIds: $recipientIds,
        );
    }
}
