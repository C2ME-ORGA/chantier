<?php

namespace App\Domains\Clients\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ClientReferenceGenerator
{
    /**
     * Generate the next unique client reference (CLI-000001, CLI-000002...).
     *
     * The sequence row is locked inside a transaction so concurrent requests
     * cannot receive the same number on databases supporting row-level locks.
     */
    public function generate(): string
    {
        return DB::transaction(function (): string {
            $sequence = DB::table('client_reference_sequences')
                ->where('name', 'client')
                ->lockForUpdate()
                ->first();

            if ($sequence === null) {
                throw new RuntimeException('La séquence des références clients est introuvable.');
            }

            $value = (int) $sequence->next_value;

            DB::table('client_reference_sequences')
                ->where('id', $sequence->id)
                ->update([
                    'next_value' => $value + 1,
                    'updated_at' => now(),
                ]);

            return 'CLI-'.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
        }, attempts: 5);
    }
}
