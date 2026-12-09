<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @phase expand
 *
 * @ticket CHAN-100
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_custom_field_definitions', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('label', 150);
            $table->text('description')->nullable();
            $table->string('type', 20);
            $table->string('scope', 20);
            $table->boolean('is_required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->json('options')->nullable();
            $table->timestamps();

            $table->index('type', 'client_custom_field_definitions_type_idx');
            $table->index(
                ['is_active', 'scope', 'sort_order'],
                'client_custom_field_definitions_active_scope_sort_idx',
            );
        });

        Schema::create('client_custom_field_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('definition_id')->constrained('client_custom_field_definitions')->restrictOnDelete();
            $table->longText('value_text')->nullable();
            $table->bigInteger('value_integer')->nullable();
            $table->decimal('value_decimal', 18, 4)->nullable();
            $table->date('value_date')->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->timestamps();

            $table->unique(
                ['client_id', 'definition_id'],
                'client_custom_field_values_client_definition_unique',
            );
            $table->index('definition_id', 'client_custom_field_values_definition_idx');
        });

        $this->addSingleTypedValueConstraint();
    }

    public function down(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement('DROP TRIGGER IF EXISTS client_custom_field_values_single_value_insert');
            $connection->statement('DROP TRIGGER IF EXISTS client_custom_field_values_single_value_update');
        }

        Schema::dropIfExists('client_custom_field_values');
        Schema::dropIfExists('client_custom_field_definitions');
    }

    private function addSingleTypedValueConstraint(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement(<<<'SQL'
                CREATE TRIGGER client_custom_field_values_single_value_insert
                BEFORE INSERT ON client_custom_field_values
                WHEN (
                    (CASE WHEN NEW.value_text IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_integer IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_decimal IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_date IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_boolean IS NOT NULL THEN 1 ELSE 0 END)
                ) <> 1
                BEGIN
                    SELECT RAISE(ABORT, 'Une valeur de champ personnalisé doit renseigner exactement une colonne typée.');
                END
            SQL);

            $connection->statement(<<<'SQL'
                CREATE TRIGGER client_custom_field_values_single_value_update
                BEFORE UPDATE ON client_custom_field_values
                WHEN (
                    (CASE WHEN NEW.value_text IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_integer IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_decimal IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_date IS NOT NULL THEN 1 ELSE 0 END)
                    + (CASE WHEN NEW.value_boolean IS NOT NULL THEN 1 ELSE 0 END)
                ) <> 1
                BEGIN
                    SELECT RAISE(ABORT, 'Une valeur de champ personnalisé doit renseigner exactement une colonne typée.');
                END
            SQL);

            return;
        }

        $connection->statement(
            'ALTER TABLE client_custom_field_values '
            .'ADD CONSTRAINT client_custom_field_values_single_value_check '
            .'CHECK ('
            .'(CASE WHEN value_text IS NOT NULL THEN 1 ELSE 0 END) '
            .'+ (CASE WHEN value_integer IS NOT NULL THEN 1 ELSE 0 END) '
            .'+ (CASE WHEN value_decimal IS NOT NULL THEN 1 ELSE 0 END) '
            .'+ (CASE WHEN value_date IS NOT NULL THEN 1 ELSE 0 END) '
            .'+ (CASE WHEN value_boolean IS NOT NULL THEN 1 ELSE 0 END) '
            .'= 1)',
        );
    }
};
