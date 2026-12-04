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
        Schema::table('clients', function (Blueprint $table): void {
            $table->foreignId('merged_into_client_id')->nullable();
            $table->timestamp('merged_at')->nullable();
            $table->index('merged_into_client_id');
            $table->foreign('merged_into_client_id')
                ->references('id')
                ->on('clients')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropForeign(['merged_into_client_id']);
            $table->dropIndex(['merged_into_client_id']);
            $table->dropColumn(['merged_into_client_id', 'merged_at']);
        });
    }
};
