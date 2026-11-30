<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ClientCompanyDetail extends Model
{
    use HasFactory;

    protected static function newFactory(): \\Database\\Factories\\ClientCompanyDetailFactory
    {
        return \\Database\\Factories\\ClientCompanyDetailFactory::new();
    }

    protected $fillable = ['client_id', 'legal_name', 'trade_name', 'siren', 'vat_number', 'legal_form', 'share_capital', 'ape_code', 'incorporation_date', 'website'];
    protected function casts(): array { return ['share_capital' => 'decimal:2', 'incorporation_date' => 'date']; }
    public function client(): BelongsTo { return $this->belongsTo('App\\Domains\\Clients\\Models\\Client'); }
}
