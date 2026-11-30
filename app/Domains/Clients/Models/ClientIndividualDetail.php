<?php

namespace App\Domains\Clients\Models;

use Database\Factories\ClientIndividualDetailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ClientIndividualDetail extends Model
{
    /** @use HasFactory<ClientIndividualDetailFactory> */
    use HasFactory;

    protected static function newFactory(): ClientIndividualDetailFactory
    {
        return ClientIndividualDetailFactory::new();
    }

    protected $fillable = ['client_id', 'title', 'first_name', 'last_name'];

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }
}
