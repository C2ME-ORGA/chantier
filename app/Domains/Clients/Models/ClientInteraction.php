<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use App\Models\User;
use Database\Factories\ClientInteractionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

final class ClientInteraction extends Model
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientInteractionFactory> */
    use HasFactory;

    public const CATEGORY_CALL = 'call';

    public const CATEGORY_EMAIL = 'email';

    public const CATEGORY_MEETING = 'meeting';

    public const CATEGORY_EXCHANGE = 'exchange';

    /**
     * @var list<string>
     */
    public const CATEGORIES = [
        self::CATEGORY_CALL,
        self::CATEGORY_EMAIL,
        self::CATEGORY_MEETING,
        self::CATEGORY_EXCHANGE,
    ];

    /**
     * @var array<string, string>
     */
    public const CATEGORY_LABELS = [
        self::CATEGORY_CALL => 'Appel téléphonique',
        self::CATEGORY_EMAIL => 'E-mail',
        self::CATEGORY_MEETING => 'Rendez-vous',
        self::CATEGORY_EXCHANGE => 'Échange commercial',
    ];

    protected static function newFactory(): ClientInteractionFactory
    {
        return ClientInteractionFactory::new();
    }

    protected $fillable = [
        'client_id',
        'contact_id',
        'category',
        'title',
        'description',
        'occurred_at',
        'actor_user_id',
    ];

    protected static function booted(): void
    {
        parent::booted();

        self::saving(function (self $interaction): void {
            if (! in_array($interaction->category, self::CATEGORIES, true)) {
                throw ValidationException::withMessages([
                    'category' => 'Le type d’interaction sélectionné est invalide.',
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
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

    /** @return BelongsTo<ClientContact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientContact', 'contact_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
