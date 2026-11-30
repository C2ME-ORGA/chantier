<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ClientContactFunction extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
    public function assignments(): HasMany { return $this->hasMany(ClientContactFunctionAssignment::class); }
    public function contacts(): BelongsToMany { return $this->belongsToMany(ClientContact::class, 'client_contact_function_assignments')->using(ClientContactFunctionAssignment::class)->withPivot(['id', 'is_primary'])->withTimestamps(); }
}
