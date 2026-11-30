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
        Schema::create('client_addresses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained('clients')->restrictOnDelete();
            $table->foreignId('client_establishment_id')->nullable()->constrained('client_establishments')->restrictOnDelete();
            $table->string('label', 100)->nullable();
            $table->string('line_1', 255);
            $table->string('line_2', 255)->nullable();
            $table->string('line_3', 255)->nullable();
            $table->string('postal_code', 20)->nullable()->index();
            $table->string('city', 150)->nullable()->index();
            $table->string('region', 150)->nullable();
            $table->char('country_code', 2)->default('FR');
            $table->string('country', 100)->default('France');
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();

            $table->index(['client_id', 'city']);
            $table->index(['client_establishment_id', 'city']);
        });

        Schema::create('client_address_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('client_address_type_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_address_id')
                ->constrained('client_addresses', indexName: 'cata_address_fk')
                ->cascadeOnDelete();
            $table->foreignId('client_address_type_id')
                ->constrained('client_address_types', indexName: 'cata_type_fk')
                ->restrictOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['client_address_id', 'client_address_type_id'], 'client_address_type_assignment_unique');
            $table->index(
                ['client_address_type_id', 'is_primary'],
                'cata_type_primary_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_address_type_assignments');
        Schema::dropIfExists('client_address_types');
        Schema::dropIfExists('client_addresses');
    }
};
