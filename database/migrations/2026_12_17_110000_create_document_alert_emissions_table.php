<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registre persistant des émissions d'alertes documentaires.
 *
 * Une ligne représente une combinaison unique version documentaire + échéance
 * + type d'alerte + seuil éventuel + destinataire + canal. L'unicité en base
 * garantit l'idempotence même en cas d'exécutions concurrentes. Les clés
 * étrangères empêchent la suppression d'une ressource encore référencée par
 * l'historique des alertes.
 *
 * @phase expand
 *
 * @ticket CHAN-102
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_alert_emissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')
                ->constrained('documents')
                ->restrictOnDelete();
            $table->foreignId('document_version_id')
                ->constrained('document_versions')
                ->restrictOnDelete();
            $table->string('alert_type', 30);
            $table->unsignedInteger('days_before')->default(0);
            $table->date('expires_at');
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->string('channel', 20);
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['document_version_id', 'expires_at', 'alert_type', 'days_before', 'user_id', 'channel'],
                'document_alert_emissions_idempotency_unique',
            );
            $table->index(
                ['document_id', 'expires_at'],
                'document_alert_emissions_document_expires_index',
            );
            $table->index(
                ['status', 'updated_at'],
                'document_alert_emissions_status_updated_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_alert_emissions');
    }
};
