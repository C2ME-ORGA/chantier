<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @phase expand
 *
 * @ticket CHAN-47
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_contacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained('clients')->restrictOnDelete();
            $table->foreignId('client_establishment_id')->nullable()->constrained('client_establishments')->restrictOnDelete();
            $table->string('title', 30)->nullable();
            $table->string('first_name', 100)->nullable();
            $table->string('last_name', 100);
            $table->string('job_title', 150)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();

            $table->index(['client_id', 'is_primary']);
            $table->index(['client_establishment_id', 'is_primary']);
        });

        Schema::create('client_contact_methods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_contact_id')->constrained('client_contacts')->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('type', 40)->nullable();
            $table->string('value', 255);
            $table->boolean('is_primary')->default(false);
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();

            $table->index(['client_contact_id', 'channel', 'type']);
        });

        Schema::create('client_contact_functions', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('client_contact_function_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_contact_id')
                ->constrained('client_contacts', indexName: 'ccfa_contact_fk')
                ->cascadeOnDelete();
            $table->foreignId('client_contact_function_id')
                ->constrained('client_contact_functions', indexName: 'ccfa_function_fk')
                ->restrictOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['client_contact_id', 'client_contact_function_id'], 'client_contact_function_assignment_unique');
            $table->index(
                ['client_contact_function_id', 'is_primary'],
                'ccfa_function_primary_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_contact_function_assignments');
        Schema::dropIfExists('client_contact_functions');
        Schema::dropIfExists('client_contact_methods');
        Schema::dropIfExists('client_contacts');
    }
};
