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

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $assignment): void {
            if (! $assignment->is_primary) {
                return;
            }
            $contact = ClientContact::withArchived()->find($assignment->client_contact_id);
            $query = self::query()
                ->where('client_contact_function_id', $assignment->client_contact_function_id)
                ->where('is_primary', true)
                ->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->getKey()));

            $query->whereHas('contact', function ($q) use ($contact): void {
                if ($contact?->client_id !== null) {
                    $q->where('client_id', $contact->client_id);
                } else {
                    $q->where('client_establishment_id', $contact?->client_establishment_id);
                }
            });

            if ($query->exists()) {
                throw ValidationException::withMessages(['is_primary' => 'Un seul contact privilégié est autorisé par fonction et par établissement.']);
            }
        });
    }

    /** @return BelongsTo<ClientContact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientContact', 'client_contact_id');
    }

    /** @return BelongsTo<ClientContactFunction, $this> */
    public function contactFunction(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientContactFunction', 'client_contact_function_id');
    }
}
