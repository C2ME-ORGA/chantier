<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ClientAddressType extends ArchivableModel
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'is_system', 'is_active'];
    protected function casts(): array { return ['is_system' => 'boolean', 'is_active' => 'boolean', 'archived_at' => 'datetime']; }
    public function assignments(): HasMany { return $this->hasMany(ClientAddressTypeAssignment::class); }
    public function addresses(): BelongsToMany { return $this->belongsToMany(ClientAddress::class, 'client_address_type_assignments')->using(ClientAddressTypeAssignment::class)->withPivot(['id', 'is_primary'])->withTimestamps(); }
}
