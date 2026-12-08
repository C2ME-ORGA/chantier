<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Services\ClientIdentifierNormalizer;
use Database\Factories\ClientContactMethodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class ClientContactMethod extends ArchivableModel
{
    /** @use HasFactory<ClientContactMethodFactory> */
    use HasFactory;

    protected static function newFactory(): ClientContactMethodFactory
    {
        return ClientContactMethodFactory::new();
    }

    protected $fillable = ['client_contact_id', 'channel', 'type', 'value', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'archived_at' => 'datetime'];
    }

    protected function assertClientMutationAllowed(): void
    {
        parent::assertClientMutationAllowed();
        $this->ensureActiveContactForMutation((int) $this->client_contact_id);
    }

    protected function assertArchiveLifecycleAllowed(): void
    {
        $this->ensureActiveContactForMutation((int) $this->client_contact_id);
    }

    protected static function booted(): void
    {
        parent::booted();
        self::saving(function (self $method): void {
            $field = match ($method->channel) {
                'email' => 'email',
                'phone' => 'phone',
                default => null,
            };

            if ($field !== null) {
                $value = $method->getAttributes()['value'] ?? null;

                if (! is_string($value)) {
                    throw ValidationException::withMessages([
                        $field => 'Cette coordonnée doit être une chaîne de caractères.',
                    ]);
                }

                if (trim($value) === '') {
                    throw ValidationException::withMessages([
                        $field => 'Une coordonnée vide ne doit pas être enregistrée ; le moyen de contact est facultatif.',
                    ]);
                }

                $normalized = app(ClientIdentifierNormalizer::class)->normalizeAndValidate([
                    $field => $value,
                ]);

                $method->value = $normalized[$field];
            }

            if (! $method->is_primary) {
                return;
            }

            // Primary methods require an explicit transaction so the parent
            // contact row lock and the uniqueness check are reliable.
            // Secondary methods skip these controls.
            if (DB::transactionLevel() === 0) {
                throw new LogicException(
                    'Un moyen de communication principal doit être sauvegardé dans une transaction active pour garantir son unicité.',
                );
            }

            // Serialize primary flag changes on the parent contact. A plain
            // unique index cannot express this rule because secondary rows may
            // repeat the same tuple.
            ClientContact::query()->whereKey($method->client_contact_id)->lockForUpdate()->first();

            if (self::query()->where('client_contact_id', $method->client_contact_id)->where('channel', $method->channel)->where('type', $method->type)->where('is_primary', true)->when($method->exists, fn ($query) => $query->whereKeyNot($method->getKey()))->exists()) {
                throw ValidationException::withMessages(['is_primary' => 'Un seul moyen principal est autorisé par contact, canal et type.']);
            }
        });
    }

    protected function assertCanBeRestored(): void
    {
        if (! $this->is_primary) {
            return;
        }

        $conflict = self::query()
            ->where('client_contact_id', $this->client_contact_id)
            ->where('channel', $this->channel)
            ->where('type', $this->type)
            ->where('is_primary', true)
            ->whereKeyNot($this->getKey());

        if ($conflict->exists()) {
            throw ValidationException::withMessages([
                'is_primary' => 'Un seul moyen principal est autorisé par contact, canal et type ; la restauration créerait un conflit.',
            ]);
        }
    }

    protected function assertParentAllowsMutation(): void
    {
        $contact = $this->contact()->withArchived()->first();

        if (! $contact instanceof ClientContact) {
            throw ValidationException::withMessages([
                'client_contact_id' => 'Le contact du moyen de communication est introuvable.',
            ]);
        }

        $contact->assertIsActiveForChildren();
    }

    /** @return BelongsTo<ClientContact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientContact', 'client_contact_id');
    }
}
