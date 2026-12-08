<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Services\ClientReferenceGenerator;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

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
    public function mergedClients(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_client_id');
    }

    /** @return MorphMany<ClientActivityLog, $this> */
    public function activityLogs(): MorphMany
    {
        return $this->morphMany(ClientActivityLog::class, 'subject');
    }

    /** @return HasMany<ClientDuplicateCandidate, $this> */
    public function duplicateCandidates(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientDuplicateCandidate');
    }

    /** @return HasMany<ClientDuplicateCandidate, $this> */
    public function candidateForDuplicateCandidates(): HasMany
    {
        return $this->hasMany(
            'App\\Domains\\Clients\\Models\\ClientDuplicateCandidate',
            'candidate_client_id',
        );
    }

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
            'merged_at' => 'datetime',
        ];
    }

    protected function assertClientMutationAllowed(): void
    {
        parent::assertClientMutationAllowed();

        // A first merge transition may set the merge link from an active
        // client. Once the client is persisted as merged, all later writes are
        // rejected; the merge operation itself must use the dedicated future
        // business action.
        $wasMerged = $this->getOriginal('merged_into_client_id') !== null
            || $this->getOriginal('merged_at') !== null;

        if ($wasMerged) {
            $this->rejectClientMutation('id', 'Cette fiche client fusionnée ne peut pas être modifiée.');
        }
    }

    protected function assertArchiveLifecycleAllowed(): void
    {
        if ($this->merged_into_client_id !== null || $this->merged_at !== null) {
            $this->rejectClientMutation('id', 'Une fiche client fusionnée ne peut pas changer d’état d’archivage.');
        }
    }
}
