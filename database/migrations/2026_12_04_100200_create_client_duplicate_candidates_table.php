<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @phase expand
 *
 * @ticket CHAN-52
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_duplicate_candidates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('candidate_client_id')->constrained('clients')->restrictOnDelete();
            $table->string('level', 20);
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('reasons')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamp('detected_at');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index('client_id');
            $table->index('candidate_client_id');
            $table->index('status');
            $table->unique(['client_id', 'candidate_client_id'], 'client_duplicate_pair_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_duplicate_candidates');
    }
};
