<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use App\Domains\Clients\Models\Concerns\TransfersClientOwnership;
use App\Models\User;
use Database\Factories\ClientNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ClientNote extends Model
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientNoteFactory> */
    use HasFactory;

    use TransfersClientOwnership;

    protected static function newFactory(): ClientNoteFactory
    {
        return ClientNoteFactory::new();
    }

    protected $fillable = ['client_id', 'user_id', 'content', 'noted_at'];

    protected function casts(): array
    {
        return ['noted_at' => 'datetime'];
    }

    protected function assertClientMutationAllowed(): void
    {
        $this->ensureActiveClientForMutation((int) $this->client_id);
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
