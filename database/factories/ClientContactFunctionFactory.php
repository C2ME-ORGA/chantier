<?php

namespace Database\Factories;

use App\Domains\Clients\Models\ClientContactFunction;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientContactFunction> */
class ClientContactFunctionFactory extends Factory
{
    protected $model = ClientContactFunction::class;

    public function definition(): array
    {
        return ['code' => strtoupper(fake()->unique()->lexify('ROLE????')), 'name' => fake()->jobTitle(), 'is_active' => true];
    }
}
