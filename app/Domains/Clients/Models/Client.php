<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Client extends ArchivableModel
{
    use HasFactory;

    protected $fillable = ['reference', 'type'];

    public function companyDetails(): HasOne { return $this->hasOne(ClientCompanyDetail::class); }
    public function individualDetails(): HasOne { return $this->hasOne(ClientIndividualDetail::class); }
    public function establishments(): HasMany { return $this->hasMany(ClientEstablishment::class); }
    public function contacts(): HasMany { return $this->hasMany(ClientContact::class)->whereNull('client_establishment_id'); }
    public function allContacts(): HasMany { return $this->hasMany(ClientContact::class); }
    public function addresses(): HasMany { return $this->hasMany(ClientAddress::class)->whereNull('client_establishment_id'); }
    public function allAddresses(): HasMany { return $this->hasMany(ClientAddress::class); }
    public function notes(): HasMany { return $this->hasMany(ClientNote::class); }

    protected function casts(): array { return ['archived_at' => 'datetime']; }
}
