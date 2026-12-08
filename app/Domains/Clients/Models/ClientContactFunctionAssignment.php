<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use Database\Factories\ClientContactFunctionAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Validation\ValidationException;

final class ClientContactFunctionAssignment extends Pivot
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientContactFunctionAssignmentFactory> */
    use HasFactory;

    public $incrementing = true;

    protected $table = 'client_contact_function_assignments';

    protected $fillable = ['client_contact_id', 'client_contact_function_id', 'is_primary'];

    protected static function newFactory(): ClientContactFunctionAssignmentFactory
    {
        return ClientContactFunctionAssignmentFactory::new();
    }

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

        self::deleting(function (self $assignment): void {
            $assignment->assertClientMutationIsAllowed();
        });
    }

    protected function assertClientMutationIsAllowed(): void
    {
        $contact = $this->contact()->withArchived()->first();

        if (! $contact instanceof ClientContact) {
            throw ValidationException::withMessages([
                'client_contact_id' => 'Le contact de l’association de fonction est introuvable.',
            ]);
        }

        $contact->assertIsActiveForChildren();
    }

    protected function assertClientMutationAllowed(): void
    {
        $this->ensureActiveContactForMutation((int) $this->client_contact_id);
    }

    /** @return BelongsTo<ClientContact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id');
    }

    /** @return BelongsTo<ClientContactFunction, $this> */
    public function contactFunction(): BelongsTo
    {
        return $this->belongsTo(ClientContactFunction::class, 'client_contact_function_id');
    }
}
