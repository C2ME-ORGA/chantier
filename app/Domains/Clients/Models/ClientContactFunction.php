<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientContactFunctionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ClientContactFunction extends Model
{
    /** @use HasFactory<ClientContactFunctionFactory> */
    use HasFactory;

    protected static function newFactory(): ClientContactFunctionFactory
    {
        return ClientContactFunctionFactory::new();
    }

    protected $fillable = ['code', 'name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<ClientContactFunctionAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany('App\\Domains\\Clients\\Models\\ClientContactFunctionAssignment');
    }

    /** @return BelongsToMany<ClientContact, $this, ClientContactFunctionAssignment, 'pivot'> */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany('App\\Domains\\Clients\\Models\\ClientContact', 'client_contact_function_assignments')->using('App\\Domains\\Clients\\Models\\ClientContactFunctionAssignment')->withPivot(['id', 'is_primary'])->withTimestamps();
    }
}
