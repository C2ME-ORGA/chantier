<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @phase migrate
 *
 * @ticket CHAN-102
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('document_versions', 'original_name')) {
            Schema::table('document_versions', function (Blueprint $table): void {
                $table->string('original_name', 255)->nullable();
            });
        }

        $this->backfillOriginalNames();

        $missingOriginalNames = DB::table('document_versions')
            ->whereNull('original_name')
            ->count();

        if ($missingOriginalNames > 0) {
            throw new RuntimeException(sprintf(
                '%d version(s) documentaire(s) conservent un nom original NULL après le backfill.',
                $missingOriginalNames,
            ));
        }

        Schema::table('document_versions', function (Blueprint $table): void {
            $table->string('original_name', 255)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('document_versions', 'original_name')) {
            return;
        }

        Schema::table('document_versions', function (Blueprint $table): void {
            $table->dropColumn('original_name');
        });
    }

    private function backfillOriginalNames(): void
    {
        DB::table('document_versions')
            ->whereNull('original_name')
            ->orderBy('id')
            ->chunkById(500, function ($versions): void {
                foreach ($versions as $version) {
                    $versionId = (int) $version->id;
                    $documentId = (int) $version->document_id;

                    $originalName = DB::table('documents')
                        ->where('id', $documentId)
                        ->value('original_name');

                    if (! is_string($originalName) || $originalName === '') {
                        throw new RuntimeException(sprintf(
                            'Version documentaire %d : le document %d est introuvable ou ne possède pas de nom original.',
                            $versionId,
                            $documentId,
                        ));
                    }

                    DB::table('document_versions')
                        ->where('id', $versionId)
                        ->whereNull('original_name')
                        ->update(['original_name' => $originalName]);
                }
            });
    }
};
