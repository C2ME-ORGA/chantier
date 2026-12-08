<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientContactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class ClientContact extends ArchivableModel
{
    /** @use HasFactory<ClientContactFactory> */
    use HasFactory;

    protected static function newFactory(): ClientContactFactory
    {
        return ClientContactFactory::new();
    }

    protected $fillable = ['client_id', 'client_establishment_id', 'title', 'first_name', 'last_name', 'job_title', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'archived_at' => 'datetime'];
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
            // Preserve the domain message raised by the saving hook when the
            // establishment does not exist.
            if (ClientEstablishment::withArchived()->find((int) $this->client_establishment_id) === null) {
                return;
            }

            $this->ensureActiveEstablishmentForMutation((int) $this->client_establishment_id);
        }
    }

    protected static function booted(): void
    {
        parent::booted();
        self::saving(function (self $contact): void {
            if (($contact->client_id === null) === ($contact->client_establishment_id === null)) {
                throw ValidationException::withMessages(['client_id' => 'Un contact doit être rattaché soit au client, soit à un établissement.']);
            }

            if (! $contact->is_primary) {
                return;
            }

            // Primary contacts require an explicit transaction: the client row
            // lock and the cross-establishment uniqueness check are only
            // reliable inside a transaction. Secondary contacts skip them.
            if (DB::transactionLevel() === 0) {
                throw new LogicException(
                    'Un contact principal doit être sauvegardé dans une transaction active pour garantir son unicité.',
                );
            }

            // The uniqueness scope spans the client and all its establishments,
            // which cannot be expressed as a simple portable unique index.
            // The client row lock serializes concurrent primary changes.
            $clientId = $contact->client_id;

            if ($clientId === null) {
                $establishment = ClientEstablishment::withArchived()->find($contact->client_establishment_id);

                if ($establishment === null) {
                    throw ValidationException::withMessages([
                        'client_establishment_id' => 'L’établissement de rattachement du contact est introuvable.',
                    ]);
                }

                $clientId = $establishment->client_id;
            }

            // Serialize primary flag changes even for callers that save the
            // model outside the dedicated contact actions.
            Client::query()->whereKey($clientId)->lockForUpdate()->first();

            $query = self::query()
                ->where('is_primary', true)
                ->when($contact->exists, fn ($query) => $query->whereKeyNot($contact->getKey()));

            $query->where(function ($q) use ($clientId): void {
                $q->where('client_id', $clientId)
                    ->orWhereIn('client_establishment_id', ClientEstablishment::query()
                        ->where('client_id', $clientId)
                        ->select('id'));
            });

            if ($query->exists()) {
                throw ValidationException::withMessages(['is_primary' => 'Un seul contact principal est autorisé par client.']);
            }
        });
    }

    protected function assertCanBeRestored(): void
    {
        if (! $this->is_primary) {
            return;
        }

        $clientId = $this->client_id;

        if ($clientId === null) {
            $establishment = ClientEstablishment::withArchived()->find($this->client_establishment_id);

            if ($establishment === null) {
                return;
            }

            $clientId = $establishment->client_id;
        }

        $query = self::query()
            ->where('is_primary', true)
            ->whereKeyNot($this->getKey())
            ->where(function ($query) use ($clientId): void {
                $query->where('client_id', $clientId)
                    ->orWhereIn('client_establishment_id', ClientEstablishment::withArchived()
                        ->where('client_id', $clientId)
                        ->select('id'));
            });

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'is_primary' => 'Un seul contact principal est autorisé par client ; la restauration créerait un conflit.',
            ]);
        }
    }

    public function assertParentIsActive(): void
    {
        if ($this->client_id !== null) {
            $client = $this->client()->withArchived()->first();

            if (! $client instanceof Client) {
                throw ValidationException::withMessages([
                    'client_id' => 'Le client du contact est introuvable.',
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
                'client_establishment_id' => 'L’établissement de rattachement du contact est introuvable.',
            ]);
        }

        if ($establishment->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement du contact est archivé ; aucune modification n’est autorisée.',
            ]);
        }

        $establishment->assertParentIsActive();
    }

    public function assertIsActiveForChildren(): void
    {
        if ($this->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_contact_id' => 'Le contact est archivé ; aucune modification de ses données n’est autorisée.',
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
        return $this->belongsTo('App\Domains\Clients\Models\Client');
    }

    /** @return BelongsTo<ClientEstablishment, $this> */
    public function establishment(): BelongsTo
    {
        return $this->belongsTo('App\Domains\Clients\Models\ClientEstablishment', 'client_establishment_id');
    }

    /** @return HasMany<ClientContactMethod, $this> */
    public function methods(): HasMany
    {
        return $this->hasMany('App\Domains\Clients\Models\ClientContactMethod');
    }

    /** @return HasMany<ClientContactFunctionAssignment, $this> */
    public function functionAssignments(): HasMany
    {
        return $this->hasMany('App\Domains\Clients\Models\ClientContactFunctionAssignment');
    }

    /** @return BelongsToMany<ClientContactFunction, $this, ClientContactFunctionAssignment, 'pivot'> */
    public function functions(): BelongsToMany
    {
        return $this->belongsToMany('App\Domains\Clients\Models\ClientContactFunction', 'client_contact_function_assignments')->using('App\Domains\Clients\Models\ClientContactFunctionAssignment')->withPivot(['id', 'is_primary'])->withTimestamps();
    }
}
