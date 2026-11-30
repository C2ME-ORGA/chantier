<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Validation\ValidationException;

final class ClientContact extends ArchivableModel
{
    use HasFactory;

    protected $fillable = ['client_id', 'client_establishment_id', 'title', 'first_name', 'last_name', 'job_title', 'is_primary'];
    protected function casts(): array { return ['is_primary' => 'boolean', 'archived_at' => 'datetime']; }

    protected static function booted(): void
    {
        parent::booted();
        static::saving(function (self $contact): void {
            if (($contact->client_id === null) === ($contact->client_establishment_id === null)) {
                throw ValidationException::withMessages(['client_id' => 'Un contact doit être rattaché soit au client, soit à un établissement.']);
            }
            if ($contact->is_primary) {
                $clientId = $contact->client_id ?? ClientEstablishment::query()->whereKey($contact->client_establishment_id)->value('client_id');
                $query = self::query()->where('is_primary', true)->when($contact->exists, fn ($query) => $query->whereKeyNot($contact->getKey()));
                $query->where(function ($q) use ($clientId): void {
                    $q->where('client_id', $clientId)->orWhereIn('client_establishment_id', ClientEstablishment::query()->where('client_id', $clientId)->select('id'));
                });
                if ($query->exists()) {
                    throw ValidationException::withMessages(['is_primary' => 'Un seul contact principal est autorisé par client.']);
                }
            }
        });
    }

    public function client(): BelongsTo { return $this->belongsTo(Client::class); }
    public function establishment(): BelongsTo { return $this->belongsTo(ClientEstablishment::class, 'client_establishment_id'); }
    public function methods(): HasMany { return $this->hasMany(ClientContactMethod::class); }
    public function functionAssignments(): HasMany { return $this->hasMany(ClientContactFunctionAssignment::class); }
    public function functions(): BelongsToMany { return $this->belongsToMany(ClientContactFunction::class, 'client_contact_function_assignments')->using(ClientContactFunctionAssignment::class)->withPivot(['id', 'is_primary'])->withTimestamps(); }
}
