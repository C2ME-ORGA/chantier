<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientEstablishmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ClientEstablishment extends ArchivableModel
{
    /** @use HasFactory<ClientEstablishmentFactory> */
    use HasFactory;

    protected static function newFactory(): ClientEstablishmentFactory
    {
        return ClientEstablishmentFactory::new();
    }

    protected $fillable = ['client_id', 'name', 'siret', 'is_head_office'];

    protected function casts(): array
    {
        return ['is_head_office' => 'boolean', 'archived_at' => 'datetime'];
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
