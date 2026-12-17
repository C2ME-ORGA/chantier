<?php

namespace App\Domains\Documents\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\DocumentAlertSettingFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Instantané daté de la configuration des alertes documentaires.
 *
 * `scope_key` vaut `global` pour la configuration globale ; une clé dédiée
 * identifiera plus tard chaque catégorie documentaire. `category_id` reste
 * NULL pour le périmètre global. L'unicité `(scope_key, effective_from)` et
 * une date d'effet permettent de retrouver les paramètres applicables à une
 * date donnée sans modifier les instantanés antérieurs.
 *
 * @property int $id
 * @property string $scope_key
 * @property int|null $category_id
 * @property bool $is_enabled
 * @property bool $in_app_notifications_enabled
 * @property bool $email_notifications_enabled
 * @property CarbonImmutable $effective_from
 */
final class DocumentAlertSetting extends Model
{
    public const GLOBAL_SCOPE_KEY = 'global';

    /** @use HasFactory<DocumentAlertSettingFactory> */
    use HasFactory;

    protected $fillable = [
        'scope_key',
        'category_id',
        'is_enabled',
        'in_app_notifications_enabled',
        'email_notifications_enabled',
        'effective_from',
    ];

    protected static function newFactory(): DocumentAlertSettingFactory
    {
        return DocumentAlertSettingFactory::new();
    }

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'in_app_notifications_enabled' => 'boolean',
            'email_notifications_enabled' => 'boolean',
        ];
    }

    /**
     * Conserve un stockage DATE strict (AAAA-MM-JJ) y compris sur SQLite.
     *
     * @return Attribute<CarbonImmutable, string>
     */
    protected function effectiveFrom(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): CarbonImmutable => CarbonImmutable::parse((string) $value)->startOfDay(),
            set: static function (mixed $value): string {
                if ($value instanceof DateTimeInterface) {
                    return CarbonImmutable::instance($value)->format('Y-m-d');
                }

                return CarbonImmutable::parse((string) $value)->format('Y-m-d');
            },
        )->withoutObjectCaching();
    }

    /** @return HasMany<DocumentAlertRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(DocumentAlertRule::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'document_alert_recipients')
            ->withTimestamps();
    }
}
