<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Services\ClientReferenceGenerator;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;
use LogicException;

final class Client extends ArchivableModel
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    protected static function newFactory(): ClientFactory
    {
        return ClientFactory::new();
    }

    protected $fillable = ['reference', 'type'];

    protected static function booted(): void
    {
        parent::booted();

        self::creating(function (self $client): void {
            $client->reference = app(ClientReferenceGenerator::class)->generate();
        });

        self::updating(function (self $client): void {
            if ($client->isDirty('reference')) {
                throw ValidationException::withMessages([
                    'reference' => 'La référence client ne peut pas être modifiée après sa création.',
                ]);
            }
        });
    }

    /** @return HasOne<ClientCompanyDetail, $this> */
    public function companyDetails(): HasOne
    {
        return $this->hasOne('App\\Domains\\Clients\\Models\\ClientCompanyDetail');
    }

    /** @return HasOne<ClientIndividualDetail, $this> */
    public function individualDetails(): HasOne
    {
        return $this->hasOne('App\\Domains\\Clients\\Models\\ClientIndividualDetail');
    }

    /** @return HasMany<ClientEstablishment, $this> */
    public function establishments(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientEstablishment');
    }

    /** @return HasMany<ClientContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientContact')->whereNull('client_establishment_id');
    }

    /** @return HasMany<ClientContact, $this> */
    public function allContacts(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientContact');
    }

    /** @return HasMany<ClientAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientAddress')->whereNull('client_establishment_id');
    }

    /** @return HasMany<ClientAddress, $this> */
    public function allAddresses(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientAddress');
    }

    /** @return HasMany<ClientNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientNote');
    }

    /** @return BelongsTo<Client, $this> */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_client_id');
    }

    /** @return HasMany<Client, $this> */
    public function mergedSources(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_client_id');
    }

    public function isMerged(): bool
    {
        return $this->merged_into_client_id !== null;
    }

    public function assertIsActive(): void
    {
        if ($this->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est archivé ; aucune modification de ses données n’est autorisée.',
            ]);
        }

        if ($this->merged_into_client_id !== null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est fusionné dans une autre fiche ; aucune modification n’est autorisée.',
            ]);
        }
    }

    protected function assertCanBeRestored(): void
    {
        if ($this->isMerged()) {
            throw ValidationException::withMessages([
                'client_id' => 'Une fiche fusionnée ne peut pas être restaurée indépendamment de sa fiche cible.',
            ]);
        }
    }

    protected function assertAdditionalMutationAllowed(): void
    {
        if (! $this->exists) {
            return;
        }

        if ($this->isDirty('reference')) {
            throw ValidationException::withMessages([
                'reference' => 'La référence client ne peut pas être modifiée après sa création.',
            ]);
        }

        if ($this->getOriginal('merged_into_client_id') !== null) {
            throw new LogicException('Une fiche client fusionnée ne peut plus être modifiée.');
        }
    }

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'merged_at' => 'datetime'];
    }
}
