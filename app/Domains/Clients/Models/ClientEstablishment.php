<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ClientEstablishment extends ArchivableModel
{
    use HasFactory;

    protected static function newFactory(): \\Database\\Factories\\ClientEstablishmentFactory
    {
        return \\Database\\Factories\\ClientEstablishmentFactory::new();
    }

    protected $fillable = ['client_id', 'name', 'siret', 'is_head_office'];
    protected function casts(): array { return ['is_head_office' => 'boolean', 'archived_at' => 'datetime']; }
    public function client(): BelongsTo { return $this->belongsTo('App\\Domains\\Clients\\Models\\Client'); }
    public function contacts(): HasMany { return $this->hasMany('App\\Domains\\Clients\\Models\\ClientContact'); }
    public function addresses(): HasMany { return $this->hasMany('App\\Domains\\Clients\\Models\\ClientAddress'); }
}
