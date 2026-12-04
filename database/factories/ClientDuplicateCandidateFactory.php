<?php

namespace Database\Factories;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientDuplicateCandidate> */
class ClientDuplicateCandidateFactory extends Factory
{
    protected $model = ClientDuplicateCandidate::class;

    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'candidate_client_id' => Client::factory(),
            'level' => ClientDuplicateCandidate::LEVEL_REVIEW,
            'score' => null,
            'reasons' => null,
            'status' => ClientDuplicateCandidate::STATUS_OPEN,
            'detected_at' => now(),
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
        ];
    }

    public function forClients(Client $client, Client $candidate): static
    {
        return $this->state(fn (): array => [
            'client_id' => $client->getKey(),
            'candidate_client_id' => $candidate->getKey(),
        ]);
    }
}
