<?php

namespace Database\Factories;

use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use App\Domains\Clients\Models\ClientCustomFieldValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientCustomFieldValue> */
class ClientCustomFieldValueFactory extends Factory
{
    protected $model = ClientCustomFieldValue::class;

    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'definition_id' => ClientCustomFieldDefinition::factory()->text(),
        ] + $this->valueAttributesForType(ClientCustomFieldType::Text);
    }

    public function forClient(Client $client): static
    {
        return $this->state(fn (): array => ['client_id' => $client->getKey()]);
    }

    public function forDefinition(ClientCustomFieldDefinition $definition): static
    {
        return $this->state(fn (): array => [
            'definition_id' => $definition->getKey(),
        ] + $this->valueAttributesForType($definition->type, $definition));
    }

    public function text(): static
    {
        return $this->typed(ClientCustomFieldType::Text);
    }

    public function longText(): static
    {
        return $this->typed(ClientCustomFieldType::LongText);
    }

    public function integer(): static
    {
        return $this->typed(ClientCustomFieldType::Integer);
    }

    public function decimal(): static
    {
        return $this->typed(ClientCustomFieldType::Decimal);
    }

    public function date(): static
    {
        return $this->typed(ClientCustomFieldType::Date);
    }

    public function boolean(): static
    {
        return $this->typed(ClientCustomFieldType::Boolean);
    }

    public function select(): static
    {
        return $this->typed(ClientCustomFieldType::Select);
    }

    public function url(): static
    {
        return $this->typed(ClientCustomFieldType::Url);
    }

    private function typed(ClientCustomFieldType $type): static
    {
        $definitionFactory = match ($type) {
            ClientCustomFieldType::Text => ClientCustomFieldDefinition::factory()->text(),
            ClientCustomFieldType::LongText => ClientCustomFieldDefinition::factory()->longText(),
            ClientCustomFieldType::Integer => ClientCustomFieldDefinition::factory()->integer(),
            ClientCustomFieldType::Decimal => ClientCustomFieldDefinition::factory()->decimal(),
            ClientCustomFieldType::Date => ClientCustomFieldDefinition::factory()->date(),
            ClientCustomFieldType::Boolean => ClientCustomFieldDefinition::factory()->boolean(),
            ClientCustomFieldType::Select => ClientCustomFieldDefinition::factory()->select(),
            ClientCustomFieldType::Url => ClientCustomFieldDefinition::factory()->url(),
        };

        return $this->state(fn (): array => [
            'definition_id' => $definitionFactory,
        ] + $this->valueAttributesForType($type));
    }

    /**
     * @return array<string, mixed>
     */
    private function valueAttributesForType(
        ClientCustomFieldType $type,
        ?ClientCustomFieldDefinition $definition = null,
    ): array {
        $attributes = [
            'value_text' => null,
            'value_integer' => null,
            'value_decimal' => null,
            'value_date' => null,
            'value_boolean' => null,
        ];

        $options = $definition?->optionList() ?? [];
        $selectValue = $options[0]->value ?? 'option_1';

        $attributes[$type->valueColumn()] = match ($type) {
            ClientCustomFieldType::Text => fake()->sentence(),
            ClientCustomFieldType::LongText => fake()->paragraph(),
            ClientCustomFieldType::Integer => fake()->numberBetween(1, 10000),
            ClientCustomFieldType::Decimal => fake()->randomFloat(4, 0, 10000),
            ClientCustomFieldType::Date => now()->subDays(fake()->numberBetween(0, 3650))->toDateString(),
            ClientCustomFieldType::Boolean => fake()->boolean(),
            ClientCustomFieldType::Select => $selectValue,
            ClientCustomFieldType::Url => 'https://example.test/'.fake()->slug(),
        };

        return $attributes;
    }
}
