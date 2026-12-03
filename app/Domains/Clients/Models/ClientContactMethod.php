<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Services\ClientIdentifierNormalizer;
use Database\Factories\ClientContactMethodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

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

            if ($method->is_primary && self::query()->where('client_contact_id', $method->client_contact_id)->where('channel', $method->channel)->where('type', $method->type)->where('is_primary', true)->when($method->exists, fn ($query) => $query->whereKeyNot($method->getKey()))->exists()) {
                throw ValidationException::withMessages(['is_primary' => 'Un seul moyen principal est autorisé par contact, canal et type.']);
            }
        });
    }

    /** @return BelongsTo<ClientContact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientContact', 'client_contact_id');
    }
}
