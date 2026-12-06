<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use Database\Factories\ClientIndividualDetailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

final class ClientIndividualDetail extends Model
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientIndividualDetailFactory> */
    use HasFactory;

    protected static function newFactory(): ClientIndividualDetailFactory
    {
        return ClientIndividualDetailFactory::new();
    }

    protected $fillable = ['client_id', 'title', 'first_name', 'last_name'];

    protected static function booted(): void
    {
        self::saving(function (self $details): void {
            $client = Client::withArchived()->find($details->client_id);

            if ($client === null || $client->type !== 'individual') {
                throw ValidationException::withMessages([
                    'client_id' => 'Les informations personnelles ne peuvent être rattachées qu’à un client de type particulier.',
                ]);
            }
        });
    }

    protected function assertClientMutationAllowed(): void
    {
        $this->ensureActiveClientForMutation((int) $this->client_id);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }
}
