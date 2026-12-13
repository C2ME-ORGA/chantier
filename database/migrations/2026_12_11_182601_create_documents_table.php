<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @phase expand
 *
 * @ticket CHAN-102
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();

            $table->string('original_name');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('type', 50);
            $table->string('mime_type', 150);
            $table->string('status', 20);

            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->index(['client_id', 'status'], 'documents_client_id_status_index');
            $table->index('type', 'documents_type_index');
            $table->index('status', 'documents_status_index');
            $table->index('created_by_user_id', 'documents_created_by_user_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
