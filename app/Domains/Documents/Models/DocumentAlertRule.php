<?php

namespace App\Domains\Documents\Models;

use App\Domains\Documents\Data\DocumentAlertType;
use Database\Factories\DocumentAlertRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Règle d'alerte rattachée à un instantané de configuration.
 *
 * Pour `before_expiration`, `days_before` porte le délai en jours et `slot`
 * distingue les trois seuils. Pour `on_expiration` et `after_expiration`,
 * `slot` vaut 1 et `days_before` est NULL.
 *
 * @property int $id
 * @property int $document_alert_setting_id
 * @property DocumentAlertType $alert_type
 * @property int $slot
 * @property int|null $days_before
 * @property bool $is_enabled
 */
final class DocumentAlertRule extends Model
{
    /** @use HasFactory<DocumentAlertRuleFactory> */
    use HasFactory;

    protected $fillable = [
        'document_alert_setting_id',
        'alert_type',
        'slot',
        'days_before',
        'is_enabled',
    ];

    protected static function newFactory(): DocumentAlertRuleFactory
    {
        return DocumentAlertRuleFactory::new();
    }

    protected function casts(): array
    {
        return [
            'alert_type' => DocumentAlertType::class,
            'slot' => 'integer',
            'days_before' => 'integer',
            'is_enabled' => 'boolean',
        ];
    }

    /** @return BelongsTo<DocumentAlertSetting, $this> */
    public function setting(): BelongsTo
    {
        return $this->belongsTo(DocumentAlertSetting::class, 'document_alert_setting_id');
    }
}
