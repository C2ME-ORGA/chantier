<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Validation\ValidationException;

final class ClientAddress extends ArchivableModel
{
    use HasFactory;

    protected $fillable = ['client_id', 'client_establishment_id', 'label', 'line_1', 'line_2', 'line_3', 'postal_code', 'city', 'region', 'country_code', 'country'];
    protected function casts(): array { return ['archived_at' => 'datetime']; }

    protected static function booted(): void
    {
        parent::booted();
        static::saving(function (self $address): void {
            if (($address->client_id === null) === ($address->client_establishment_id === null)) {
                throw ValidationException::withMessages(['client_id' => 'Une adresse doit être rattachée soit au client, soit à un établissement.']);
            }
        });
    }

    public function client(): BelongsTo { return $this->belongsTo(Client::class); }
    public function establishment(): BelongsTo { return $this->belongsTo(ClientEstablishment::class, 'client_establishment_id'); }
    public function typeAssignments(): HasMany { return $this->hasMany(ClientAddressTypeAssignment::class); }
    public function types(): BelongsToMany { return $this->belongsToMany(ClientAddressType::class, 'client_address_type_assignments')->using(ClientAddressTypeAssignment::class)->withPivot(['id', 'is_primary'])->withTimestamps(); }
}
