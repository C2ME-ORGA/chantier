<?php

use App\Domains\Clients\Models\Client;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;

it('crée des versions uniques et séquentielles sous concurrence MariaDB', function (): void {
    if (! function_exists('proc_open')) {
        test()->markTestSkipped('Cette vérification nécessite proc_open.');
    }

    $workerCount = 6;
    $connectionConfig = config('database.connections.'.config('database.default'));
    config(['database.connections.store_version_concurrency' => $connectionConfig]);
    DB::purge('store_version_concurrency');

    $setup = DB::connection('store_version_concurrency');
    $userId = null;
    $clientId = null;
    $documentId = null;
    $permissionId = null;
    $permissionCreated = false;
    $directory = null;
    $documentsRoot = null;
    $processes = [];

    try {
        $userId = $setup->table('users')->insertGetId([
            'name' => 'Concurrency Version Worker',
            'email' => 'store-version-'.bin2hex(random_bytes(6)).'@example.test',
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = $setup->table('permissions')
            ->where('name', 'documents.versions.create')
            ->where('guard_name', 'web')
            ->value('id');

        if ($permissionId === null) {
            $permissionId = $setup->table('permissions')->insertGetId([
                'name' => 'documents.versions.create',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $permissionCreated = true;
        }

        $setup->table('model_has_permissions')->insert([
            'permission_id' => $permissionId,
            'model_type' => User::class,
            'model_id' => $userId,
        ]);

        $clientId = $setup->table('clients')->insertGetId([
            'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
            'type' => 'company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $documentId = $setup->table('documents')->insertGetId([
            'client_id' => $clientId,
            'original_name' => 'initial.pdf',
            'title' => 'Document concurrent',
            'description' => null,
            'type' => 'contrat',
            'mime_type' => 'application/pdf',
            'status' => 'active',
            'created_by_user_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $setup->table('document_versions')->insert([
            'document_id' => $documentId,
            'original_name' => 'initial.pdf',
            'version_number' => 1,
            'storage_operation_id' => (string) Str::uuid(),
            'storage_name' => 'initial.pdf',
            'storage_path' => 'initial/initial.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1,
            'checksum_sha256' => hash('sha256', 'initial'),
            'uploaded_by_user_id' => null,
            'issued_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $directory = sys_get_temp_dir().'/store-document-version-'.bin2hex(random_bytes(8));
        $documentsRoot = $directory.'/documents';
        mkdir($documentsRoot, 0700, true);

        $script = sprintf(
            <<<'PHP'
<?php
require %s;
$app = require %s;
$app->make(%s)->bootstrap();
config(['filesystems.disks.documents.root' => getenv('DOCUMENTS_TEST_ROOT')]);
Illuminate\Support\Facades\Storage::forgetDisk('documents');
$actor = App\Models\User::query()->findOrFail((int) $argv[1]);
$document = App\Domains\Documents\Models\Document::query()->findOrFail((int) $argv[2]);
$file = new Illuminate\Http\UploadedFile($argv[3], 'version-'.$argv[4].'.pdf', 'application/pdf', null, true);
$version = $app->make(App\Domains\Documents\Actions\StoreDocumentVersion::class)->handle($actor, $document, $file);
echo $version->version_number;
PHP,
            var_export(base_path('vendor/autoload.php'), true),
            var_export(base_path('bootstrap/app.php'), true),
            var_export(Kernel::class, true),
        );

        $scriptPath = $directory.'/worker.php';
        file_put_contents($scriptPath, $script);

        $pdfBytes = StoreDocumentFixture::pdfBytes();
        $environment = getenv() ?: [];
        $environment = array_merge($environment, [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => (string) config('database.default'),
            'DB_HOST' => (string) ($connectionConfig['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($connectionConfig['port'] ?? 3306),
            'DB_DATABASE' => (string) $connectionConfig['database'],
            'DB_USERNAME' => (string) $connectionConfig['username'],
            'DB_PASSWORD' => (string) ($connectionConfig['password'] ?? ''),
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'DOCUMENTS_TEST_ROOT' => $documentsRoot,
        ]);

        for ($index = 0; $index < $workerCount; $index++) {
            $filePath = $directory.'/version-'.$index.'.pdf';
            file_put_contents($filePath, $pdfBytes);

            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $scriptPath, (string) $userId, (string) $documentId, $filePath, (string) $index],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $environment,
            );

            if (! is_resource($process)) {
                throw new RuntimeException('Impossible de démarrer un processus de test concurrent.');
            }

            $processes[] = ['process' => $process, 'pipes' => $pipes];
        }

        $versions = [];

        foreach ($processes as $worker) {
            $stdout = stream_get_contents($worker['pipes'][1]);
            $stderr = stream_get_contents($worker['pipes'][2]);
            fclose($worker['pipes'][1]);
            fclose($worker['pipes'][2]);

            $exitCode = proc_close($worker['process']);

            expect($exitCode)->toBe(0, (string) $stderr);
            $versions[] = (int) trim((string) $stdout);
        }

        sort($versions);
        $expected = range(2, $workerCount + 1);

        expect($versions)->toBe($expected)
            ->and(array_unique($versions))->toHaveCount($workerCount);

        $storedVersions = $setup->table('document_versions')
            ->where('document_id', $documentId)
            ->orderBy('version_number')
            ->pluck('version_number')
            ->map(static fn ($value): int => (int) $value)
            ->all();

        expect($storedVersions)->toBe(range(1, $workerCount + 1))
            ->and($setup->table('document_versions')->where('document_id', $documentId)->count())
            ->toBe($workerCount + 1)
            ->and(count(glob($documentsRoot.'/*/*') ?: []))->toBe($workerCount);
    } finally {
        foreach ($processes as $worker) {
            if (is_resource($worker['process'])) {
                foreach ($worker['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                proc_terminate($worker['process']);
                proc_close($worker['process']);
            }
        }

        if ($documentId !== null) {
            $setup->table('document_versions')->where('document_id', $documentId)->delete();
            $setup->table('documents')->where('id', $documentId)->delete();
        }

        if ($clientId !== null) {
            $setup->table('client_activity_logs')
                ->where('subject_type', (new Client)->getMorphClass())
                ->where('subject_id', $clientId)
                ->delete();
            $setup->table('clients')->where('id', $clientId)->delete();
        }

        if ($userId !== null) {
            $setup->table('model_has_permissions')
                ->where('model_type', User::class)
                ->where('model_id', $userId)
                ->delete();
            $setup->table('users')->where('id', $userId)->delete();
        }

        if ($permissionCreated && $permissionId !== null) {
            $setup->table('permissions')->where('id', $permissionId)->delete();
        }

        DB::purge('store_version_concurrency');

        if ($directory !== null && is_dir($directory)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $file) {
                if ($file->isDir()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }

            rmdir($directory);
        }
    }
});
