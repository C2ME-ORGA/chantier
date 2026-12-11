<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ValidatesClientCustomFieldInput;
use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Services\ClientCustomFieldOptionSynchronizer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Updates a custom field definition.
 *
 * The technical code is immutable, the label never rewrites it, and a type
 * change is refused as soon as the definition owns values.
 */
final class UpdateClientCustomFieldDefinition
{
    use ValidatesClientCustomFieldInput;

    private const PERMISSION = 'clients.champs_personnalises.manage';

    public function __construct(
        private readonly ClientCustomFieldOptionSynchronizer $optionSynchronizer,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(
        User $actor,
        ClientCustomFieldDefinition $definition,
        array $data,
    ): ClientCustomFieldDefinition {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les champs personnalisés des clients.');
        }

        return DB::transaction(function () use ($definition, $data): ClientCustomFieldDefinition {
            $locked = ClientCustomFieldDefinition::query()
                ->whereKey($definition->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof ClientCustomFieldDefinition) {
                throw ValidationException::withMessages([
                    'id' => 'La définition de champ personnalisé est introuvable.',
                ]);
            }

            $this->assertCodeIsNotChanged($locked, $data);

            $currentType = $locked->type;
            $targetType = array_key_exists('type', $data)
                ? $this->customFieldType($data['type'])
                : $currentType;

            if ($targetType !== $currentType && $locked->values()->exists()) {
                throw ValidationException::withMessages([
                    'type' => 'Le type d’un champ personnalisé possédant déjà des valeurs ne peut pas être modifié. Désactivez ce champ et créez-en un nouveau.',
                ]);
            }

            $attributes = [];

            if (array_key_exists('label', $data)) {
                $attributes['label'] = $this->customFieldLabel($data['label']);
            }

            if (array_key_exists('description', $data)) {
                $attributes['description'] = $this->customFieldStringOrNull($data['description']);
            }

            if (array_key_exists('scope', $data)) {
                $attributes['scope'] = $this->customFieldScope($data['scope']);
            }

            if (array_key_exists('is_required', $data)) {
                $attributes['is_required'] = $this->customFieldBoolean($data['is_required'], 'is_required', false);
            }

            if (array_key_exists('is_active', $data)) {
                $attributes['is_active'] = $this->customFieldBoolean($data['is_active'], 'is_active', true);
            }

            if (array_key_exists('sort_order', $data)) {
                $attributes['sort_order'] = $this->customFieldInteger($data['sort_order'], 'sort_order', 0);
            }

            if ($targetType !== $currentType) {
                $attributes['type'] = $targetType;
            }

            $attributes['options'] = $this->resolveOptions($locked, $data, $currentType, $targetType);

            $locked->fill($attributes);
            $locked->save();

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{value: string, label: string, is_active: bool}>|null
     */
    private function resolveOptions(
        ClientCustomFieldDefinition $definition,
        array $data,
        ClientCustomFieldType $currentType,
        ClientCustomFieldType $targetType,
    ): ?array {
        if ($targetType !== ClientCustomFieldType::Select) {
            if (array_key_exists('options', $data)) {
                // Reject non-empty options on a non-select definition.
                $this->optionSynchronizer->prepare($targetType, $data['options'], $definition);
            }

            // Existing options are configuration history: changing the type
            // never physically removes them from the stored definition.
            $options = [];

            foreach ($definition->optionList() as $option) {
                $options[] = $option->toArray();
            }

            return $options === [] ? null : $options;
        }

        $options = array_key_exists('options', $data)
            ? $data['options']
            : ($currentType === ClientCustomFieldType::Select ? $definition->options : null);

        return $this->optionSynchronizer->prepare($targetType, $options, $definition);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertCodeIsNotChanged(ClientCustomFieldDefinition $definition, array $data): void
    {
        if (! array_key_exists('code', $data)) {
            return;
        }

        $code = is_string($data['code']) ? trim($data['code']) : null;

        if ($code !== $definition->code) {
            throw ValidationException::withMessages([
                'code' => 'Le code technique d’un champ personnalisé ne peut pas être modifié.',
            ]);
        }
    }
}
