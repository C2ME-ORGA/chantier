<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Actions\Concerns\ValidatesClientCommercialConditionInput;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Services\ClientCommercialConditionActivityRecorder;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates the single commercial condition sheet owned by a client.
 *
 * The client row is locked so concurrent creates serialize on the same
 * aggregate, while the SQL unique constraint remains the final guarantee.
 * The activity entry is appended in the same transaction as the condition.
 */
final class CreateClientCommercialCondition
{
    use InteractsWithClientRelations;
    use ValidatesClientCommercialConditionInput;

    public function __construct(
        private readonly ClientCommercialConditionActivityRecorder $activityRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, array $data): ClientCommercialCondition
    {
        $this->authorize(
            $actor,
            'clients.conditions_commerciales.create',
            'Vous n’êtes pas autorisé à créer les conditions commerciales de ce client.',
        );

        $attributes = $this->commercialConditionAttributes($data, creating: true);

        try {
            return DB::transaction(function () use ($actor, $client, $attributes): ClientCommercialCondition {
                $lockedClient = $this->lockWritableClient($client);

                if (ClientCommercialCondition::query()
                    ->where('client_id', $lockedClient->getKey())
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'client_id' => 'Ce client possède déjà une fiche de conditions commerciales.',
                    ]);
                }

                $this->resolveBillingAddress($lockedClient, $attributes['billing_address_id'] ?? null);

                $condition = new ClientCommercialCondition($attributes);
                $condition->client_id = $lockedClient->getKey();
                $condition->save();
                $condition->refresh();

                $this->activityRecorder->recordCreated($actor, $lockedClient, $condition);

                return $condition;
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ($this->isCommercialConditionUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'client_id' => 'Ce client possède déjà une fiche de conditions commerciales.',
                ]);
            }

            throw $exception;
        }
    }
}
