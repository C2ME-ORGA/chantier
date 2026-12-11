<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use App\Domains\Clients\Models\Concerns\TransfersClientOwnership;
use Database\Factories\ClientCustomFieldValueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $client_id
 * @property int $definition_id
 * @property string|null $value_text
 * @property int|null $value_integer
 * @property string|null $value_decimal
 * @property Carbon|null $value_date
 * @property bool|null $value_boolean
 */
final class ClientCustomFieldValue extends Model
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientCustomFieldValueFactory> */
    use HasFactory;

    use TransfersClientOwnership;

    protected static function newFactory(): ClientCustomFieldValueFactory
    {
        return ClientCustomFieldValueFactory::new();
    }

    protected $fillable = [
        'client_id',
        'definition_id',
        'value_text',
        'value_integer',
        'value_decimal',
        'value_date',
        'value_boolean',
    ];

    protected function casts(): array
    {
        return [
            'value_integer' => 'integer',
            'value_decimal' => 'decimal:4',
            'value_date' => 'date',
            'value_boolean' => 'boolean',
        ];
    }

    protected function assertClientMutationAllowed(): void
    {
        $this->ensureActiveClientForMutation((int) $this->client_id);
    }

    /**
     * The standard mutation guard only wraps save(). Deletion of a custom
     * field value is also a write on the client aggregate and must respect
     * the archived / merged lifecycle. Business actions verify the client
     * state before deleting.
     */
    public function delete(): ?bool
    {
        if (! $this->clientMutationGuardBypassed) {
            $this->assertClientMutationAllowed();
        }

        return parent::delete();
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }

    /** @return BelongsTo<ClientCustomFieldDefinition, $this> */
    public function definition(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientCustomFieldDefinition', 'definition_id');
    }
}
