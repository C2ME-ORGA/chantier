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
        Schema::create('client_duplicate_candidates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('candidate_client_id')->constrained('clients')->restrictOnDelete();
            $table->string('level', 20);
            $table->decimal('score', 8, 4)->nullable();
            $table->json('reasons')->nullable();
            $table->string('status', 20);
            $table->timestamp('detected_at');
            $table->foreignId('reviewed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            /*
             * The generated columns make the pair invariant enforceable by
             * SQL as well as by ClientDuplicateCandidate's model event. CASE
             * is supported by both SQLite and MariaDB for stored columns.
             */
            $table->unsignedBigInteger('canonical_client_id')->storedAs(
                'CASE WHEN client_id < candidate_client_id THEN client_id ELSE candidate_client_id END',
            );
            $table->unsignedBigInteger('canonical_candidate_client_id')->storedAs(
                'CASE WHEN client_id < candidate_client_id THEN candidate_client_id ELSE client_id END',
            );

            $table->index(['client_id', 'status']);
            $table->index(['candidate_client_id', 'status']);
            $table->index('status');
            $table->unique(
                ['canonical_client_id', 'canonical_candidate_client_id'],
                'client_duplicate_candidates_pair_unique',
            );
        });

        $this->addSelfPairConstraint();
    }

    public function down(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement('DROP TRIGGER IF EXISTS client_duplicate_candidates_not_self_insert');
            $connection->statement('DROP TRIGGER IF EXISTS client_duplicate_candidates_not_self_update');
        }

        Schema::dropIfExists('client_duplicate_candidates');
    }

    private function addSelfPairConstraint(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement(<<<'SQL'
                CREATE TRIGGER client_duplicate_candidates_not_self_insert
                BEFORE INSERT ON client_duplicate_candidates
                WHEN NEW.client_id = NEW.candidate_client_id
                BEGIN
                    SELECT RAISE(ABORT, 'Un client ne peut pas être candidat de lui-même.');
                END
            SQL);

            $connection->statement(<<<'SQL'
                CREATE TRIGGER client_duplicate_candidates_not_self_update
                BEFORE UPDATE ON client_duplicate_candidates
                WHEN NEW.client_id = NEW.candidate_client_id
                BEGIN
                    SELECT RAISE(ABORT, 'Un client ne peut pas être candidat de lui-même.');
                END
            SQL);

            return;
        }

        $connection->statement(
            'ALTER TABLE client_duplicate_candidates '
            .'ADD CONSTRAINT client_duplicate_candidates_not_self_check '
            .'CHECK (client_id <> candidate_client_id)',
        );
    }
};
