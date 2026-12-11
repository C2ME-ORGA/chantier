<?php

namespace Database\Factories;

use App\Domains\Clients\Data\ClientCustomFieldScope;
use App\Domains\Clients\Data\ClientCustomFieldType;
use App\Domains\Clients\Models\ClientCustomFieldDefinition;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientCustomFieldDefinition> */
class ClientCustomFieldDefinitionFactory extends Factory
{
    protected $model = ClientCustomFieldDefinition::class;

    public function definition(): array
    {
        return [
            'code' => fake()->unique()->numerify('champ_########'),
            'label' => ucfirst(fake()->word().' '.fake()->word()),
            'description' => null,
            'type' => ClientCustomFieldType::Text,
            'scope' => ClientCustomFieldScope::All,
            'is_required' => false,
            'is_active' => true,
            'sort_order' => 0,
            'options' => null,
        ];
    }

    public function text(): static
    {
        return $this->state(fn (): array => ['type' => ClientCustomFieldType::Text, 'options' => null]);
    }

    public function longText(): static
    {
        return $this->state(fn (): array => ['type' => ClientCustomFieldType::LongText, 'options' => null]);
    }

    public function integer(): static
    {
        return $this->state(fn (): array => ['type' => ClientCustomFieldType::Integer, 'options' => null]);
    }

    public function decimal(): static
    {
        return $this->state(fn (): array => ['type' => ClientCustomFieldType::Decimal, 'options' => null]);
    }

    public function date(): static
    {
        return $this->state(fn (): array => ['type' => ClientCustomFieldType::Date, 'options' => null]);
    }

    public function boolean(): static
    {
        return $this->state(fn (): array => ['type' => ClientCustomFieldType::Boolean, 'options' => null]);
    }

    public function url(): static
    {
        return $this->state(fn (): array => ['type' => ClientCustomFieldType::Url, 'options' => null]);
    }

    /**
     * @param  list<array{value: string, label: string, is_active?: bool}>  $options
     */
    public function select(array $options = []): static
    {
        return $this->state(fn (): array => [
            'type' => ClientCustomFieldType::Select,
            'options' => $options !== [] ? $options : [
                ['value' => 'option_1', 'label' => 'Option 1', 'is_active' => true],
            ],
        ]);
    }

    public function forCompany(): static
    {
        return $this->state(fn (): array => ['scope' => ClientCustomFieldScope::Company]);
    }

    public function forIndividual(): static
    {
        return $this->state(fn (): array => ['scope' => ClientCustomFieldScope::Individual]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function required(): static
    {
        return $this->state(fn (): array => ['is_required' => true]);
    }
}
