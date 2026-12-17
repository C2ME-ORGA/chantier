<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajoute une date d'expiration facultative à chaque version documentaire.
 *
 * Les versions historiques restent sans date (NULL), sans backfill.
 *
 * @phase expand
 *
 * @ticket CHAN-102
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_versions', function (Blueprint $table): void {
            $table->date('expires_at')->nullable()->after('issued_at');
        });
    }

    public function down(): void
    {
        Schema::table('document_versions', function (Blueprint $table): void {
            $table->dropColumn('expires_at');
        });
    }
};
