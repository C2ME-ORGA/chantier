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
        Schema::create('clients', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->string('type', 20)->index();
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('client_company_details', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->unique()->constrained('clients')->restrictOnDelete();
            $table->string('legal_name');
            $table->string('trade_name')->nullable();
            $table->char('siren', 9)->nullable()->unique();
            $table->string('vat_number', 20)->nullable()->unique();
            $table->string('legal_form', 100)->nullable();
            $table->decimal('share_capital', 15, 2)->nullable();
            $table->string('ape_code', 10)->nullable()->index();
            $table->date('incorporation_date')->nullable();
            $table->string('website')->nullable();
            $table->timestamps();
        });

        Schema::create('client_individual_details', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->unique()->constrained('clients')->restrictOnDelete();
            $table->string('title', 30)->nullable();
            $table->string('first_name', 100);
            $table->string('last_name', 100)->index();
            $table->timestamps();
        });

        Schema::create('client_establishments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->string('name')->nullable();
            $table->char('siret', 14)->nullable()->unique();
            $table->boolean('is_head_office')->default(false);
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();

            $table->index(['client_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_establishments');
        Schema::dropIfExists('client_individual_details');
        Schema::dropIfExists('client_company_details');
        Schema::dropIfExists('clients');
    }
};
