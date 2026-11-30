<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ClientIndividualDetail extends Model
{
    use HasFactory;

    protected static function newFactory(): \\Database\\Factories\\ClientIndividualDetailFactory
    {
        return \\Database\\Factories\\ClientIndividualDetailFactory::new();
    }

    protected $fillable = ['client_id', 'title', 'first_name', 'last_name'];
    public function client(): BelongsTo { return $this->belongsTo('App\\Domains\\Clients\\Models\\Client'); }
}
