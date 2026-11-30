<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCompanyDetail;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientCompanyDetail> */
class ClientCompanyDetailFactory extends Factory
{
    protected $model = ClientCompanyDetail::class;

    public function definition(): array
    {
        return ['client_id' => Client::factory(), 'legal_name' => fake()->company(), 'trade_name' => null, 'siren' => null, 'vat_number' => null, 'legal_form' => 'SARL', 'share_capital' => fake()->randomFloat(2, 1000, 100000), 'ape_code' => '2511Z', 'incorporation_date' => fake()->date(), 'website' => fake()->url()];
    }
}
