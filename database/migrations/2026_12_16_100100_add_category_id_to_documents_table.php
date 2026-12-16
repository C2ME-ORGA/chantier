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
        if (Schema::hasColumn('documents', 'category_id')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            $table->foreignId('category_id')
                ->nullable()
                ->constrained('document_categories')
                ->restrictOnDelete();

            $table->index('category_id', 'documents_category_id_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('documents', 'category_id')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropForeign(['category_id']);
            $table->dropIndex('documents_category_id_index');
            $table->dropColumn('category_id');
        });
    }
};
