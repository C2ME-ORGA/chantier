<?php

namespace App\Domains\Clients\Models;

use App\Models\User;
use Database\Factories\ClientActivityLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

final class ClientActivityLog extends Model
{
    /** @use HasFactory<ClientActivityLogFactory> */
    use HasFactory;

    protected static function newFactory(): ClientActivityLogFactory
    {
        return ClientActivityLogFactory::new();
    }

    protected $fillable = ['subject_type', 'subject_id', 'action', 'actor_user_id', 'occurred_at', 'context'];

    protected static function booted(): void
    {
        self::updating(function (self $log): void {
            throw new LogicException('Les entrées du journal d’activité client ne peuvent pas être modifiées.');
        });

        self::deleting(function (self $log): void {
            throw new LogicException('Les entrées du journal d’activité client ne peuvent pas être supprimées.');
        });
    }

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'context' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
