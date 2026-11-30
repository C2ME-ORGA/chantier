<?php

namespace App\Domains\Clients\Models;

use App\Models\User;
use Database\Factories\ClientNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ClientNote extends Model
{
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
