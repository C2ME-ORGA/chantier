<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Validation\ValidationException;

final class ClientAddressTypeAssignment extends Pivot
{
    public $incrementing = true;

    protected $table = 'client_address_type_assignments';

    protected $fillable = ['client_address_id', 'client_address_type_id', 'is_primary'];

    protected function casts(): array { return ['is_primary' => 'boolean']; }

    protected static function booted(): void
    {
        static::saving(function (self $assignment): void {
            if (! $assignment->is_primary) { return; }
            $address = ClientAddress::withArchived()->find($assignment->client_address_id);
            $owner = $address?->client_id ? 'client:'.$address->client_id : 'establishment:'.$address?->client_establishment_id;
            $query = self::query()->where('client_address_type_id', $assignment->client_address_type_id)->where('is_primary', true)->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->getKey()));
            if (str_starts_with((string) $owner, 'client:')) {
                $clientId = (int) substr($owner, 7);
                $query->whereHas('address', fn ($q) => $q->where('client_id', $clientId)->orWhereIn('client_establishment_id', ClientEstablishment::withArchived()->where('client_id', $clientId)->select('id')));
            } else {
                $query->whereHas('address', fn ($q) => $q->where('client_establishment_id', $address?->client_establishment_id));
            }
            if ($query->exists()) { throw ValidationException::withMessages(['is_primary' => 'Une seule adresse principale est autorisée par type et propriétaire.']); }
        });
    }

    public function address(): BelongsTo { return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientAddress', 'client_address_id'); }

    public function addressType(): BelongsTo { return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientAddressType', 'client_address_type_id'); }
}
