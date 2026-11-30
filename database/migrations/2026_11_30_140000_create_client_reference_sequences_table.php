<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

/**
 * @phase expand
 *
 * @ticket CHAN-49
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_reference_sequences', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50)->unique();
            $table->unsignedBigInteger('next_value')->default(1);
            $table->timestamps();
        });

        DB::table('client_reference_sequences')->insert([
            'name' => 'client',
            'next_value' => $this->nextClientReferenceValue(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function nextClientReferenceValue(): int
    {
        if (! Schema::hasTable('clients') || ! Schema::hasColumn('clients', 'reference')) {
            return 1;
        }

        $maxValue = 0;

        DB::table('clients')
            ->where('reference', 'like', 'CLI-%')
            ->orderBy('id')
            ->pluck('reference')
            ->each(function (string $reference) use (&$maxValue): void {
                if (preg_match('/^CLI-(\\d+)$/D', $reference, $matches) === 1) {
                    $maxValue = max($maxValue, (int) $matches[1]);
                }
            });

        return $maxValue + 1;
    }

    public function down(): void
    {
        Schema::dropIfExists('client_reference_sequences');
    }
};
