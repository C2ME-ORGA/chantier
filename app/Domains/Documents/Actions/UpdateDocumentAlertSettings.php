<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Domains\Documents\Services\DocumentAlertRecipientDirectory;
use App\Domains\Documents\Services\DocumentExpirationService;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enregistre la configuration globale des alertes documentaires.
 *
 * Un instantané est daté du jour courant. Une modification le même jour met à
 * jour cet instantané ; une modification un autre jour crée un nouvel
 * instantané afin de préserver l'historique applicable aux dates antérieures.
 * L'unicité `(scope_key, effective_from)` protège la création concurrente ;
 * une collision est rejouée pour mettre à jour l'instantané créé entre-temps.
 */
final class UpdateDocumentAlertSettings
{
    private const PERMISSION = 'documents.alerts.manage';

    private const REQUIRED_BEFORE_RULES = 3;

    private const MAX_DAYS_BEFORE = 365;

    private const MAX_PERSISTENCE_ATTEMPTS = 3;

    public function __construct(
        private readonly DocumentExpirationService $expiration,
        private readonly DocumentAlertRecipientDirectory $recipients,
    ) {}

    public function handle(User $actor, DocumentAlertSettingsData $data): DocumentAlertSetting
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les alertes documentaires.');
        }

        $beforeRules = $this->validateBeforeRules($data->beforeExpirationRules);
        $recipientIds = $this->recipients->resolveActiveIds($data->recipientIds);
        $effectiveFrom = $this->expiration->today()->toDateString();
        $persistenceAttempts = 0;

        while (true) {
            try {
                return DB::transaction(function () use ($data, $beforeRules, $recipientIds, $effectiveFrom): DocumentAlertSetting {
                    $setting = DocumentAlertSetting::query()
                        ->where('scope_key', DocumentAlertSetting::GLOBAL_SCOPE_KEY)
                        ->where('effective_from', $effectiveFrom)
                        ->lockForUpdate()
                        ->first();

                    $attributes = [
                        'is_enabled' => $data->isEnabled,
                        'in_app_notifications_enabled' => $data->inAppNotificationsEnabled,
                        'email_notifications_enabled' => $data->emailNotificationsEnabled,
                    ];

                    if ($setting instanceof DocumentAlertSetting) {
                        $setting->fill($attributes);
                        $setting->save();
                    } else {
                        $setting = DocumentAlertSetting::query()->create($attributes + [
                            'scope_key' => DocumentAlertSetting::GLOBAL_SCOPE_KEY,
                            'category_id' => null,
                            'effective_from' => $effectiveFrom,
                        ]);
                    }

                    $setting->rules()->delete();
                    $setting->rules()->createMany($this->ruleRows($setting, $beforeRules, $data));
                    $setting->recipients()->sync($recipientIds);

                    return $setting->refresh();
                }, attempts: self::MAX_PERSISTENCE_ATTEMPTS);
            } catch (UniqueConstraintViolationException $exception) {
                $persistenceAttempts++;

                if ($persistenceAttempts >= self::MAX_PERSISTENCE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  list<DocumentAlertRuleData>  $rules
     * @return list<array{slot: int, days_before: int, is_enabled: bool}>
     */
    private function validateBeforeRules(array $rules): array
    {
        if (count($rules) !== self::REQUIRED_BEFORE_RULES) {
            throw ValidationException::withMessages([
                'before_expiration_rules' => 'Les trois seuils de prévenance avant expiration doivent être renseignés.',
            ]);
        }

        $validated = [];
        $seenDays = [];
        $previousDays = null;

        foreach ($rules as $index => $rule) {
            $field = 'before_'.($index + 1).'_days';
            $days = $rule->daysBefore;

            if ($days < 1 || $days > self::MAX_DAYS_BEFORE) {
                throw ValidationException::withMessages([
                    $field => 'Le délai de prévenance doit être compris entre 1 et 365 jours.',
                ]);
            }

            if (isset($seenDays[$days])) {
                throw ValidationException::withMessages([
                    $field => 'Chaque seuil de prévenance doit utiliser un délai distinct.',
                ]);
            }

            if ($previousDays !== null && $days >= $previousDays) {
                throw ValidationException::withMessages([
                    $field => 'Les délais de prévenance doivent être strictement décroissants (délai 1 > délai 2 > délai 3).',
                ]);
            }

            $seenDays[$days] = true;
            $previousDays = $days;
            $validated[] = [
                'slot' => $index + 1,
                'days_before' => $days,
                'is_enabled' => $rule->isEnabled,
            ];
        }

        return $validated;
    }

    /**
     * @param  list<array{slot: int, days_before: int, is_enabled: bool}>  $beforeRules
     * @return list<array<string, mixed>>
     */
    private function ruleRows(DocumentAlertSetting $setting, array $beforeRules, DocumentAlertSettingsData $data): array
    {
        $rows = [];

        foreach ($beforeRules as $rule) {
            $rows[] = [
                'document_alert_setting_id' => $setting->getKey(),
                'alert_type' => DocumentAlertType::BeforeExpiration,
                'slot' => $rule['slot'],
                'days_before' => $rule['days_before'],
                'is_enabled' => $rule['is_enabled'],
            ];
        }

        $rows[] = [
            'document_alert_setting_id' => $setting->getKey(),
            'alert_type' => DocumentAlertType::OnExpiration,
            'slot' => 1,
            'days_before' => null,
            'is_enabled' => $data->onExpirationEnabled,
        ];

        $rows[] = [
            'document_alert_setting_id' => $setting->getKey(),
            'alert_type' => DocumentAlertType::AfterExpiration,
            'slot' => 1,
            'days_before' => null,
            'is_enabled' => $data->afterExpirationEnabled,
        ];

        return $rows;
    }
}
