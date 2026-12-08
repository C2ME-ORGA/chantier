<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use Database\Factories\ClientAddressTypeAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Validation\ValidationException;

final class ClientAddressTypeAssignment extends Pivot
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientAddressTypeAssignmentFactory> */
    use HasFactory;

    public $incrementing = true;

    protected $table = 'client_address_type_assignments';

    protected $fillable = ['client_address_id', 'client_address_type_id', 'is_primary'];

    protected static function newFactory(): ClientAddressTypeAssignmentFactory
    {
        return ClientAddressTypeAssignmentFactory::new();
    }

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $assignment): void {
            if (! $assignment->is_primary) {
                return;
            }
            $address = ClientAddress::withArchived()->find($assignment->client_address_id);
            $query = self::query()
                ->where('client_address_type_id', $assignment->client_address_type_id)
                ->where('is_primary', true)
                ->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->getKey()));

            $query->whereHas('address', function ($q) use ($address): void {
                if ($address?->client_id !== null) {
                    $q->where('client_id', $address->client_id);
                } else {
                    $q->where('client_establishment_id', $address?->client_establishment_id);
                }
            });

            if ($query->exists()) {
                throw ValidationException::withMessages(['is_primary' => 'Une seule adresse principale est autorisée par type et propriétaire.']);
            }
        });

        self::deleting(function (self $assignment): void {
            $assignment->assertClientMutationIsAllowed();
        });
    }

    protected function assertClientMutationIsAllowed(): void
    {
        $address = $this->address()->withArchived()->first();

        if (! $address instanceof ClientAddress) {
            throw ValidationException::withMessages([
                'client_address_id' => 'L’adresse de l’association de type est introuvable.',
            ]);
        }

        $address->assertIsActiveForChildren();
    }

    protected function assertClientMutationAllowed(): void
    {
        $this->ensureActiveAddressForMutation((int) $this->client_address_id);
    }

    /** @return BelongsTo<ClientAddress, $this> */
    public function address(): BelongsTo
    {
        return $this->belongsTo(ClientAddress::class, 'client_address_id');
    }

    /** @return BelongsTo<ClientAddressType, $this> */
    public function addressType(): BelongsTo
    {
        return $this->belongsTo(ClientAddressType::class, 'client_address_type_id');
    }
}
