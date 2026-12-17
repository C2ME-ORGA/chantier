<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajoute le jeton de réservation et l'échéance de bail aux émissions d'alerte.
 *
 * Les colonnes sont nullables pour rester compatibles avec les lignes
 * existantes. Une ligne en cours de traitement avant cette migration est
 * récupérable après expiration de son ancien délai via `updated_at`.
 *
 * @phase expand
 *
 * @ticket CHAN-102
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_alert_emissions', function (Blueprint $table): void {
            $table->string('claim_token', 64)->nullable()->after('status');
            $table->timestamp('lease_expires_at')->nullable()->after('claim_token');

            $table->unique('claim_token', 'document_alert_emissions_claim_token_unique');
            $table->index(
                ['status', 'lease_expires_at'],
                'document_alert_emissions_status_lease_expires_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('document_alert_emissions', function (Blueprint $table): void {
            $table->dropUnique('document_alert_emissions_claim_token_unique');
            $table->dropIndex('document_alert_emissions_status_lease_expires_index');
            $table->dropColumn(['claim_token', 'lease_expires_at']);
        });
    }
};
