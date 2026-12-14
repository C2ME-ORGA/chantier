<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @phase expand
 *
 * Table technique de suivi du jeu de données de démonstration. Aucune table
 * métier n’est modifiée et aucune donnée de démonstration n’est créée ici.
 *
 * @ticket CHAN-47
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_seed_records', function (Blueprint $table): void {
            $table->id();
            $table->string('registry_key', 150)->unique();
            $table->string('kind', 50);
            $table->string('subject_type', 191)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id'], 'demo_seed_records_subject_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_seed_records');
    }
};
