<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ClientEstablishment extends ArchivableModel
{
    use HasFactory;

    protected $fillable = ['client_id', 'name', 'siret', 'is_head_office'];
    protected function casts(): array { return ['is_head_office' => 'boolean', 'archived_at' => 'datetime']; }
    public function client(): BelongsTo { return $this->belongsTo(Client::class); }
    public function contacts(): HasMany { return $this->hasMany(ClientContact::class); }
    public function addresses(): HasMany { return $this->hasMany(ClientAddress::class); }
}
