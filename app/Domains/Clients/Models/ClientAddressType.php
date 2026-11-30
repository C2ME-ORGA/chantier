<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientAddressTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ClientAddressType extends ArchivableModel
{
    /** @use HasFactory<ClientAddressTypeFactory> */
    use HasFactory;

    protected static function newFactory(): ClientAddressTypeFactory
    {
        return ClientAddressTypeFactory::new();
    }

    protected $fillable = ['code', 'name', 'is_system', 'is_active'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_active' => 'boolean', 'archived_at' => 'datetime'];
    }

    /** @return HasMany<ClientAddressTypeAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientAddressTypeAssignment');
    }

    /** @return BelongsToMany<ClientAddress, $this, ClientAddressTypeAssignment, 'pivot'> */
    public function addresses(): BelongsToMany
    {
        return $this->belongsToMany('App\\Domains\\Clients\\Models\\ClientAddress', 'client_address_type_assignments')->using('App\\Domains\\Clients\\Models\\ClientAddressTypeAssignment')->withPivot(['id', 'is_primary'])->withTimestamps();
    }
}
