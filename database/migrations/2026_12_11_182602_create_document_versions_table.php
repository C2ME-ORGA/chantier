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
        Schema::create('document_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->restrictOnDelete();

            $table->unsignedInteger('version_number');
            $table->string('storage_name');
            $table->string('storage_path', 500);
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('size_bytes');
            $table->char('checksum_sha256', 64);
            $table->uuid('storage_operation_id')->unique();

            $table->foreignId('uploaded_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('issued_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['document_id', 'version_number'],
                'document_versions_document_version_unique',
            );
            $table->index('uploaded_by_user_id', 'document_versions_uploaded_by_user_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_versions');
    }
};
