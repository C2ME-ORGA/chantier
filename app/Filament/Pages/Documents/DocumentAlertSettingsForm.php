<?php

namespace App\Filament\Pages\Documents;

use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Data\DocumentAlertSettingsData;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;

/**
 * Formulaire de configuration globale des alertes documentaires.
 */
final class DocumentAlertSettingsForm
{
    /**
     * @param  array<int, string>  $recipientOptions
     * @return array<int, Component>
     */
    public static function components(array $recipientOptions): array
    {
        return [
            Section::make('Activation générale')
                ->description('Activez ou suspendez l’ensemble du dispositif d’alertes documentaires.')
                ->icon('heroicon-o-bell-alert')
                ->schema([
                    Toggle::make('is_enabled')
                        ->label('Activer les alertes documentaires')
                        ->helperText('Lorsque cette option est désactivée, aucune alerte n’est envoyée, quel que soit le réglage des seuils et des canaux.'),
                ]),
            Section::make('Échéances')
                ->description('Chaque alerte peut être activée indépendamment. Les délais de prévenance sont exprimés en jours avant la date d’expiration.')
                ->icon('heroicon-o-calendar-days')
                ->schema([
                    Toggle::make('before_1_enabled')
                        ->label('Première prévenance avant expiration')
                        ->default(true),
                    TextInput::make('before_1_days')
                        ->label('Délai (jours avant expiration)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(365)
                        ->required()
                        ->default(30),
                    Toggle::make('before_2_enabled')
                        ->label('Deuxième prévenance avant expiration')
                        ->default(true),
                    TextInput::make('before_2_days')
                        ->label('Délai (jours avant expiration)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(365)
                        ->required()
                        ->default(15),
                    Toggle::make('before_3_enabled')
                        ->label('Troisième prévenance avant expiration')
                        ->default(true),
                    TextInput::make('before_3_days')
                        ->label('Délai (jours avant expiration)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(365)
                        ->required()
                        ->default(7),
                    Toggle::make('on_expiration_enabled')
                        ->label('Alerter le jour de l’expiration')
                        ->helperText('Alerte le jour même où la date d’expiration est atteinte.')
                        ->default(true),
                    Toggle::make('after_expiration_enabled')
                        ->label('Alerter après expiration')
                        ->helperText('Signale les documents dont la date d’expiration est dépassée.')
                        ->default(true),
                ])
                ->columns(2),
            Section::make('Canaux de notification')
                ->description('Choisissez les canaux utilisés pour l’envoi des alertes via les notifications Laravel.')
                ->icon('heroicon-o-paper-airplane')
                ->schema([
                    Toggle::make('in_app_notifications_enabled')
                        ->label('Notifications internes')
                        ->helperText('Notification dans l’application (canal de base de données).')
                        ->default(true),
                    Toggle::make('email_notifications_enabled')
                        ->label('Notifications par e-mail')
                        ->helperText('Notification envoyée à l’adresse e-mail des destinataires.')
                        ->default(true),
                ])
                ->columns(2),
            Section::make('Destinataires')
                ->description('Sélectionnez un ou plusieurs utilisateurs actifs. La configuration est globale dans cette version.')
                ->icon('heroicon-o-users')
                ->schema([
                    Select::make('recipient_ids')
                        ->label('Destinataires')
                        ->multiple()
                        ->searchable()
                        ->native(false)
                        ->options($recipientOptions)
                        ->placeholder('Sélectionner un ou plusieurs destinataires.'),
                ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromData(DocumentAlertSettingsData $data): array
    {
        $rules = $data->beforeExpirationRules;
        $fallbackDays = [30, 15, 7];
        $state = [
            'is_enabled' => $data->isEnabled,
            'in_app_notifications_enabled' => $data->inAppNotificationsEnabled,
            'email_notifications_enabled' => $data->emailNotificationsEnabled,
            'on_expiration_enabled' => $data->onExpirationEnabled,
            'after_expiration_enabled' => $data->afterExpirationEnabled,
            'recipient_ids' => $data->recipientIds,
        ];

        for ($index = 0; $index < 3; $index++) {
            $rule = $rules[$index] ?? new DocumentAlertRuleData($fallbackDays[$index], true);
            $slot = $index + 1;
            $state['before_'.$slot.'_enabled'] = $rule->isEnabled;
            $state['before_'.$slot.'_days'] = $rule->daysBefore;
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function toData(array $state): DocumentAlertSettingsData
    {
        $bool = static fn (mixed $value): bool => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value;
        $int = static fn (mixed $value): int => is_int($value) ? $value : (int) $value;
        $recipientIds = [];

        if (is_array($state['recipient_ids'] ?? null)) {
            foreach ($state['recipient_ids'] as $recipientId) {
                $recipientIds[] = $int($recipientId);
            }
        }

        return new DocumentAlertSettingsData(
            isEnabled: $bool($state['is_enabled'] ?? true),
            inAppNotificationsEnabled: $bool($state['in_app_notifications_enabled'] ?? true),
            emailNotificationsEnabled: $bool($state['email_notifications_enabled'] ?? true),
            beforeExpirationRules: [
                new DocumentAlertRuleData(
                    daysBefore: $int($state['before_1_days'] ?? 30),
                    isEnabled: $bool($state['before_1_enabled'] ?? true),
                ),
                new DocumentAlertRuleData(
                    daysBefore: $int($state['before_2_days'] ?? 15),
                    isEnabled: $bool($state['before_2_enabled'] ?? true),
                ),
                new DocumentAlertRuleData(
                    daysBefore: $int($state['before_3_days'] ?? 7),
                    isEnabled: $bool($state['before_3_enabled'] ?? true),
                ),
            ],
            onExpirationEnabled: $bool($state['on_expiration_enabled'] ?? true),
            afterExpirationEnabled: $bool($state['after_expiration_enabled'] ?? true),
            recipientIds: $recipientIds,
        );
    }
}
