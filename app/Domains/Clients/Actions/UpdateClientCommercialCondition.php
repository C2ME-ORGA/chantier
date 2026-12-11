<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Actions\Concerns\ValidatesClientCommercialConditionInput;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientCommercialCondition;
use App\Domains\Clients\Services\ClientCommercialConditionActivityRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Updates the commercial condition sheet owned by a client.
 *
 * Independent fields support partial updates. The discount type and value must
 * still be supplied together so an existing rule cannot be made inconsistent.
 * Only actual changes are appended to the client activity log, in the same
 * transaction as the condition update.
 */
final class UpdateClientCommercialCondition
{
    use InteractsWithClientRelations;
    use ValidatesClientCommercialConditionInput;

    public function __construct(
        private readonly ClientCommercialConditionActivityRecorder $activityRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(
        User $actor,
        Client $client,
        int $conditionId,
        array $data,
    ): ClientCommercialCondition {
        $this->authorize(
            $actor,
            'clients.conditions_commerciales.update',
            'Vous n’êtes pas autorisé à modifier les conditions commerciales de ce client.',
        );

        $attributes = $this->commercialConditionAttributes($data, creating: false);

        return DB::transaction(function () use ($actor, $client, $conditionId, $attributes): ClientCommercialCondition {
            $lockedClient = $this->lockWritableClient($client);

            $condition = ClientCommercialCondition::query()
                ->whereKey($conditionId)
                ->where('client_id', $lockedClient->getKey())
                ->lockForUpdate()
                ->first();

            if (! $condition instanceof ClientCommercialCondition) {
                throw ValidationException::withMessages([
                    'id' => 'La fiche de conditions commerciales est introuvable ou n’appartient pas à ce client.',
                ]);
            }

            $before = $this->activityRecorder->snapshot($condition);

            if (array_key_exists('billing_address_id', $attributes)) {
                $this->resolveBillingAddress($lockedClient, $attributes['billing_address_id']);
            }

            $condition->fill($attributes);
            $condition->save();
            $condition->refresh();

            $this->activityRecorder->recordUpdated($actor, $lockedClient, $condition, $before);

            return $condition;
        }, attempts: 3);
    }
}
