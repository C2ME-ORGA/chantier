<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @phase expand
 *
 * @ticket CHAN-101
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_commercial_conditions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->unique()->constrained('clients')->restrictOnDelete();

            $table->unsignedInteger('payment_term_days')->nullable();
            $table->string('payment_due_rule', 20)->nullable();
            $table->string('payment_method', 50)->nullable();

            $table->foreignId('billing_address_id')
                ->nullable()
                ->constrained('client_addresses')
                ->nullOnDelete();

            $table->decimal('late_payment_penalty_rate', 5, 2)->nullable();
            $table->decimal('recovery_fee_amount', 15, 2)->nullable();

            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 15, 2)->nullable();
            $table->string('pricing_category', 100)->nullable();

            $table->char('currency', 3)->default('EUR');

            $table->text('billing_notes')->nullable();
            $table->text('commercial_notes')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_commercial_conditions');
    }
};
