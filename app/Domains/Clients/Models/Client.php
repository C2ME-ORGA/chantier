<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Client extends ArchivableModel
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    protected static function newFactory(): ClientFactory
    {
        return ClientFactory::new();
    }

    protected $fillable = ['reference', 'type'];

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

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }
}
