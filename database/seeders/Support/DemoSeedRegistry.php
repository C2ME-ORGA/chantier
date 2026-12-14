<?php

namespace Database\Seeders\Support;

use Illuminate\Support\Facades\DB;

/**
 * Stable registry for demonstration records.
 *
 * The registry is deliberately kept outside the business tables: no business
 * schema is modified to carry a demonstration marker. Each entry owns a stable
 * registry key and points to the created subject through a polymorphic pair.
 */
final class DemoSeedRegistry
{
    public function subjectId(string $key): ?int
    {
        $record = DB::table('demo_seed_records')
            ->where('registry_key', $key)
            ->first(['subject_id']);

        if ($record === null || $record->subject_id === null) {
            return null;
        }

        return (int) $record->subject_id;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function register(
        string $key,
        string $kind,
        int $subjectId,
        ?string $subjectType = null,
        array $metadata = [],
    ): void {
        $now = now();

        DB::table('demo_seed_records')->updateOrInsert(
            ['registry_key' => $key],
            [
                'kind' => $kind,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }
}
