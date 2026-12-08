<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Models\Concerns\GuardsClientMutation;
use App\Domains\Clients\Services\ClientIdentifierNormalizer;
use Database\Factories\ClientCompanyDetailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * @property Carbon|null $incorporation_date
 */
final class ClientCompanyDetail extends Model
{
    use GuardsClientMutation;

    /** @use HasFactory<ClientCompanyDetailFactory> */
    use HasFactory;

    protected static function newFactory(): ClientCompanyDetailFactory
    {
        return ClientCompanyDetailFactory::new();
    }

    protected $fillable = ['client_id', 'legal_name', 'trade_name', 'siren', 'vat_number', 'legal_form', 'share_capital', 'ape_code', 'incorporation_date', 'website'];

    protected static function booted(): void
    {
        self::saving(function (self $details): void {
            $client = Client::withArchived()->find($details->client_id);

            if ($client === null || $client->type !== 'company') {
                throw ValidationException::withMessages([
                    'client_id' => 'Les informations société ne peuvent être rattachées qu’à un client de type entreprise.',
                ]);
            }

            $normalized = app(ClientIdentifierNormalizer::class)->normalizeAndValidate([
                'siren' => $details->siren,
                'vat_number' => $details->vat_number,
            ]);

            $details->siren = $normalized['siren'];
            $details->vat_number = $normalized['vat_number'];
        });

        self::deleting(function (self $details): void {
            $details->assertClientMutationIsAllowed();
        });
    }

    protected function assertClientMutationIsAllowed(): void
    {
        $client = $this->client()->withArchived()->first();

        if (! $client instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client des informations société est introuvable.',
            ]);
        }

        $client->assertIsActive();
    }

    protected function casts(): array
    {
        return ['share_capital' => 'decimal:2', 'incorporation_date' => 'date'];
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
}
