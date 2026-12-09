<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Data\ClientCustomFieldOption;
use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientCustomFieldType;
use Database\Factories\ClientCustomFieldDefinitionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * @property ClientCustomFieldType $type
 * @property ClientCustomFieldScope $scope
 * @property array<int, array<string, mixed>>|null $options
 * @property bool $is_required
 * @property bool $is_active
 * @property int $sort_order
 */
final class ClientCustomFieldDefinition extends Model
{
    /** @use HasFactory<ClientCustomFieldDefinitionFactory> */
    use HasFactory;

    protected static function newFactory(): ClientCustomFieldDefinitionFactory
    {
        return ClientCustomFieldDefinitionFactory::new();
    }

    protected $fillable = [
        'code',
        'label',
        'description',
        'type',
        'scope',
        'is_required',
        'is_active',
        'sort_order',
        'options',
    ];

    protected static function booted(): void
    {
        self::updating(function (self $definition): void {
            if ($definition->isDirty('code')) {
                throw ValidationException::withMessages([
                    'code' => 'Le code technique d’un champ personnalisé ne peut pas être modifié.',
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'type' => ClientCustomFieldType::class,
            'scope' => ClientCustomFieldScope::class,
            'options' => 'array',
            'is_required' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return HasMany<ClientCustomFieldValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientCustomFieldValue', 'definition_id');
    }

    /**
     * @return list<ClientCustomFieldOption>
     */
    public function optionList(): array
    {
        return array_values(array_map(
            static fn (array $option): ClientCustomFieldOption => ClientCustomFieldOption::fromArray($option),
            $this->options ?? [],
        ));
    }

    public function optionLabel(string $value): ?string
    {
        foreach ($this->optionList() as $option) {
            if ($option->value === $value) {
                return $option->label;
            }
        }

        return null;
    }
}
