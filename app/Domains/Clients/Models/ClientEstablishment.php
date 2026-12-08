<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Services\ClientIdentifierNormalizer;
use Database\Factories\ClientEstablishmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

final class ClientEstablishment extends ArchivableModel
{
    /** @use HasFactory<ClientEstablishmentFactory> */
    use HasFactory;

    protected static function newFactory(): ClientEstablishmentFactory
    {
        return ClientEstablishmentFactory::new();
    }

    protected $fillable = ['client_id', 'name', 'siret', 'is_head_office'];

    protected static function booted(): void
    {
        parent::booted();

        self::saving(function (self $establishment): void {
            $client = Client::withArchived()->find($establishment->client_id);
            if ($client === null || $client->type !== 'company') {
                throw ValidationException::withMessages([
                    'client_id' => 'Un établissement ne peut être rattaché qu’à un client de type entreprise.',
                ]);
            }

            $siren = $client->companyDetails?->siren;

            $normalized = app(ClientIdentifierNormalizer::class)->normalizeAndValidate([
                'siren' => $siren,
                'siret' => $establishment->siret,
            ]);

            $establishment->siret = $normalized['siret'];
        });
    }

    public function assertParentIsActive(): void
    {
        $client = $this->client()->withArchived()->first();

        if (! $client instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client de l’établissement est introuvable.',
            ]);
        }

        $client->assertIsActive();
    }

    protected function assertParentAllowsMutation(): void
    {
        $this->assertParentIsActive();
    }

    protected function casts(): array
    {
        return ['is_head_office' => 'boolean', 'archived_at' => 'datetime'];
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
        $this->ensureActiveClientForMutation((int) $this->client_id);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }

    /** @return HasMany<ClientContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientContact');
    }

    /** @return HasMany<ClientAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientAddress');
    }
}
