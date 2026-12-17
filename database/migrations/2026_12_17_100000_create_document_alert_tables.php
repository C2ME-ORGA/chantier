<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persistance versionnée de la configuration des alertes documentaires.
 *
 * Une ligne de `document_alert_settings` représente un instantané applicable
 * à partir d'une date donnée. `scope_key` est non nullable et identifie le
 * périmètre : `global` aujourd'hui, une clé dédiée par catégorie plus tard.
 * `category_id` reste nullable (NULL = configuration globale). L'unicité
 * porte sur `(scope_key, effective_from)` afin de garantir un seul instantané
 * par périmètre et par date, y compris pour le périmètre global.
 * Les règles et destinataires appartiennent à l'instantané afin de retrouver
 * exactement les paramètres applicables à une date passée.
 *
 * @phase expand
 *
 * @ticket CHAN-102
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_alert_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_key', 64);
            $table->foreignId('category_id')
                ->nullable()
                ->constrained('document_categories')
                ->cascadeOnDelete();
            $table->boolean('is_enabled')->default(true);
            $table->boolean('in_app_notifications_enabled')->default(true);
            $table->boolean('email_notifications_enabled')->default(true);
            $table->date('effective_from');
            $table->timestamps();

            $table->index('category_id', 'document_alert_settings_category_id_index');
            $table->unique(
                ['scope_key', 'effective_from'],
                'document_alert_settings_scope_effective_unique',
            );
        });

        Schema::create('document_alert_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_alert_setting_id')
                ->constrained('document_alert_settings')
                ->cascadeOnDelete();
            $table->string('alert_type', 30);
            $table->unsignedInteger('slot')->default(1);
            $table->unsignedInteger('days_before')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();

            $table->unique(
                ['document_alert_setting_id', 'alert_type', 'slot'],
                'document_alert_rules_setting_type_slot_unique',
            );
        });

        Schema::create('document_alert_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_alert_setting_id')
                ->constrained('document_alert_settings')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->timestamps();

            $table->unique(
                ['document_alert_setting_id', 'user_id'],
                'document_alert_recipients_setting_user_unique',
            );
            $table->index('user_id', 'document_alert_recipients_user_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_alert_recipients');
        Schema::dropIfExists('document_alert_rules');
        Schema::dropIfExists('document_alert_settings');
    }
};
