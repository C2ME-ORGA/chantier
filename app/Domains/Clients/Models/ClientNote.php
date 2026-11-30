<?php

namespace App\Domains\Clients\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ClientNote extends Model
{
    use HasFactory;

    protected $fillable = ['client_id', 'user_id', 'content', 'noted_at'];
    protected function casts(): array { return ['noted_at' => 'datetime']; }
    public function client(): BelongsTo { return $this->belongsTo(Client::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
