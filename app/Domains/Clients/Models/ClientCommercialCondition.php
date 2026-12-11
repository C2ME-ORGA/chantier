<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientCommercialConditionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ClientCommercialCondition extends Model
{
    /** @use HasFactory<ClientCommercialConditionFactory> */
    use HasFactory;

    protected static function newFactory(): ClientCommercialConditionFactory
    {
        return ClientCommercialConditionFactory::new();
    }

    protected $fillable = [
        'client_id',
        'payment_term_days',
        'payment_due_rule',
        'payment_method',
        'billing_address_id',
        'late_payment_penalty_rate',
        'recovery_fee_amount',
        'discount_type',
        'discount_value',
        'pricing_category',
        'currency',
        'billing_notes',
        'commercial_notes',
    ];

    protected function casts(): array
    {
        return [
            'payment_term_days' => 'integer',
            'late_payment_penalty_rate' => 'decimal:2',
            'recovery_fee_amount' => 'decimal:2',
            'discount_value' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }

    /** @return BelongsTo<ClientAddress, $this> */
    public function billingAddress(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\ClientAddress', 'billing_address_id');
    }
}
