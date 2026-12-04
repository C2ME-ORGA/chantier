<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use App\Models\User;
use Database\Factories\ClientNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

final class ClientNote extends Model
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientNoteFactory> */
    use HasFactory;

    protected static function newFactory(): ClientNoteFactory
    {
        return ClientNoteFactory::new();
    }

    protected $fillable = ['client_id', 'user_id', 'content', 'noted_at'];

    protected function casts(): array
    {
        return ['noted_at' => 'datetime'];
    }

    protected function assertClientMutationIsAllowed(): void
    {
        $client = $this->client()->withArchived()->first();

        if (! $client instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client de la note est introuvable.',
            ]);
        }

        $client->assertIsActive();
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
