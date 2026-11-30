<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Validation\ValidationException;

final class ClientContactFunctionAssignment extends Pivot
{
    public $incrementing = true;

    protected $table = 'client_contact_function_assignments';

    protected $fillable = ['client_contact_id', 'client_contact_function_id', 'is_primary'];

    protected function casts(): array { return ['is_primary' => 'boolean']; }

    protected static function booted(): void
    {
        static::saving(function (self $assignment): void {
            if (! $assignment->is_primary) { return; }
            $contact = ClientContact::withArchived()->find($assignment->client_contact_id);
            $clientId = $contact?->client_id ?? ($contact?->client_establishment_id ? ClientEstablishment::withArchived()->whereKey($contact->client_establishment_id)->value('client_id') : null);
            $query = self::query()->where('client_contact_function_id', $assignment->client_contact_function_id)->where('is_primary', true)->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->getKey()));
            if ($clientId !== null) {
                $query->whereHas('contact', function ($q) use ($clientId): void {
                    $q->where('client_id', $clientId)->orWhereIn('client_establishment_id', ClientEstablishment::withArchived()->where('client_id', $clientId)->select('id'));
                });
            }
            if ($query->exists()) { throw ValidationException::withMessages(['is_primary' => 'Une seule attribution principale est autorisée par fonction et client.']); }
        });
    }

    public function contact(): BelongsTo { return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientContact', 'client_contact_id'); }

    public function contactFunction(): BelongsTo { return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientContactFunction', 'client_contact_function_id'); }
}
