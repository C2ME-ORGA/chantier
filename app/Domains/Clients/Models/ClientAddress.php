<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientAddressFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

final class ClientAddress extends ArchivableModel
{
    /** @use HasFactory<ClientAddressFactory> */
    use HasFactory;

    protected static function newFactory(): ClientAddressFactory
    {
        return ClientAddressFactory::new();
    }

    protected $fillable = ['client_id', 'client_establishment_id', 'label', 'line_1', 'line_2', 'line_3', 'postal_code', 'city', 'region', 'country_code', 'country'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    protected function assertClientMutationAllowed(): void
    {
        parent::assertClientMutationAllowed();
        $this->assertParentAllowsArchiveLifecycle();
    }

    protected function assertArchiveLifecycleAllowed(): void
    {
        $this->assertParentAllowsArchiveLifecycle();
    }

    private function assertParentAllowsArchiveLifecycle(): void
    {
        if ($this->client_id !== null) {
            $this->ensureActiveClientForMutation((int) $this->client_id);

            return;
        }

        if ($this->client_establishment_id !== null) {
            $this->ensureActiveEstablishmentForMutation((int) $this->client_establishment_id);
        }
    }

    protected static function booted(): void
    {
        parent::booted();
        self::saving(function (self $address): void {
            if (($address->client_id === null) === ($address->client_establishment_id === null)) {
                throw ValidationException::withMessages(['client_id' => 'Une adresse doit être rattachée soit au client, soit à un établissement.']);
            }
        });
    }

    protected function assertCanBeRestored(): void
    {
        foreach ($this->typeAssignments()->where('is_primary', true)->get() as $assignment) {
            $conflict = $assignment->newQuery()
                ->where('client_address_type_id', $assignment->client_address_type_id)
                ->where('is_primary', true)
                ->whereKeyNot($assignment->getKey())
                ->whereHas('address', function ($query): void {
                    if ($this->client_id !== null) {
                        $query->where('client_id', $this->client_id);
                    } else {
                        $query->where('client_establishment_id', $this->client_establishment_id);
                    }
                });

            if ($conflict->exists()) {
                throw ValidationException::withMessages([
                    'is_primary' => 'Une seule adresse principale est autorisée par type et propriétaire ; la restauration créerait un conflit.',
                ]);
            }
        }
    }

    public function assertParentIsActive(): void
    {
        if ($this->client_id !== null) {
            $client = $this->client()->withArchived()->first();

            if (! $client instanceof Client) {
                throw ValidationException::withMessages([
                    'client_id' => 'Le client de l’adresse est introuvable.',
                ]);
            }

            $client->assertIsActive();

            return;
        }

        if ($this->client_establishment_id === null) {
            return;
        }

        $establishment = $this->establishment()->withArchived()->first();

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement de l’adresse est introuvable.',
            ]);
        }

        if ($establishment->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement de l’adresse est archivé ; aucune modification n’est autorisée.',
            ]);
        }

        $establishment->assertParentIsActive();
    }

    public function assertIsActiveForChildren(): void
    {
        if ($this->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_address_id' => 'L’adresse est archivée ; aucune modification de ses données n’est autorisée.',
            ]);
        }

        $this->assertParentIsActive();
    }

    protected function assertParentAllowsMutation(): void
    {
        $this->assertParentIsActive();
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }

    /** @return BelongsTo<ClientEstablishment, $this> */
    public function establishment(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientEstablishment', 'client_establishment_id');
    }

    /** @return HasMany<ClientAddressTypeAssignment, $this> */
    public function typeAssignments(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientAddressTypeAssignment');
    }

    /** @return BelongsToMany<ClientAddressType, $this, ClientAddressTypeAssignment, 'pivot'> */
    public function types(): BelongsToMany
    {
        return $this->belongsToMany('App\\Domains\\Clients\\Models\\ClientAddressType', 'client_address_type_assignments')->using('App\\Domains\\Clients\\Models\\ClientAddressTypeAssignment')->withPivot(['id', 'is_primary'])->withTimestamps();
    }
}
