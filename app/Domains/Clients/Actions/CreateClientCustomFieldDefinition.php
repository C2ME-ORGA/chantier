<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ValidatesClientCustomFieldInput;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Services\ClientCustomFieldCodeGenerator;
use App\Domains\Clients\Services\ClientCustomFieldOptionSynchronizer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a custom field definition and generates its stable technical code.
 */
final class CreateClientCustomFieldDefinition
{
    use ValidatesClientCustomFieldInput;

    private const PERMISSION = 'clients.champs_personnalises.manage';

    private const MAX_CODE_ATTEMPTS = 5;

    public function __construct(
        private readonly ClientCustomFieldCodeGenerator $codeGenerator,
        private readonly ClientCustomFieldOptionSynchronizer $optionSynchronizer,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, array $data): ClientCustomFieldDefinition
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les champs personnalisés des clients.');
        }

        $label = $this->customFieldLabel($data['label'] ?? null);
        $type = $this->customFieldType($data['type'] ?? null);
        $scope = $this->customFieldScope($data['scope'] ?? null);
        $options = $this->optionSynchronizer->prepare($type, $data['options'] ?? null);

        $attributes = [
            'label' => $label,
            'description' => $this->customFieldStringOrNull($data['description'] ?? null),
            'type' => $type,
            'scope' => $scope,
            'is_required' => $this->customFieldBoolean($data['is_required'] ?? null, 'is_required', false),
            'is_active' => $this->customFieldBoolean($data['is_active'] ?? null, 'is_active', true),
            'sort_order' => $this->customFieldInteger($data['sort_order'] ?? null, 'sort_order', 0),
            'options' => $options,
        ];

        $reservedCodes = [];

        for ($attempt = 1; $attempt <= self::MAX_CODE_ATTEMPTS; $attempt++) {
            $code = $this->codeGenerator->generate($label, $reservedCodes);
            $reservedCodes[] = $code;

            try {
                return DB::transaction(
                    fn (): ClientCustomFieldDefinition => ClientCustomFieldDefinition::create([
                        'code' => $code,
                    ] + $attributes),
                );
            } catch (QueryException $exception) {
                if (! $this->isCodeUniqueViolation($exception)) {
                    throw $exception;
                }
            }
        }

        throw ValidationException::withMessages([
            'code' => 'Le code technique du champ personnalisé n’a pas pu être généré de manière unique après plusieurs tentatives. Réessayez.',
        ]);
    }

    private function isCodeUniqueViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();

        if ((string) $sqlState !== '23000') {
            return false;
        }

        return str_contains($exception->getMessage(), 'client_custom_field_definitions_code_unique')
            || str_contains($exception->getMessage(), 'client_custom_field_definitions.code');
    }
}
