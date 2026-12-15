<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Actions\StoreDocumentVersion;
use App\Domains\Documents\Models\Document;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Domains\Documents\Support\StoreDocumentFixture;
use Tests\MariaDbIntegration\MariaDbIntegrationTestCase;

uses(MariaDbIntegrationTestCase::class);

beforeEach(function (): void {
    $this->originalDefault = DB::getDefaultConnection();
    $this->directConfig = config('database.connections.'.$this->originalDefault);
    config(['database.connections.integration_direct' => $this->directConfig]);
    DB::purge('integration_direct');

    $this->setup = DB::connection('integration_direct');
    $this->tempRoot = sys_get_temp_dir().'/document-commit-ambiguity-'.bin2hex(random_bytes(8));
    mkdir($this->tempRoot, 0700, true);

    $this->userId = $this->setup->table('users')->insertGetId([
        'name' => 'Commit Ambiguity Worker',
        'email' => 'commit-ambiguity-'.bin2hex(random_bytes(6)).'@example.test',
        'password' => bcrypt('password'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->permissionId = $this->setup->table('permissions')
        ->where('name', 'documents.versions.create')
        ->where('guard_name', 'web')
        ->value('id');
    $this->permissionCreated = false;

    if ($this->permissionId === null) {
        $this->permissionId = $this->setup->table('permissions')->insertGetId([
            'name' => 'documents.versions.create',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->permissionCreated = true;
    }

    $this->setup->table('model_has_permissions')->insert([
        'permission_id' => $this->permissionId,
        'model_type' => User::class,
        'model_id' => $this->userId,
    ]);

    $this->documentId = null;
    $this->clientId = null;
    $this->proxy = null;

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    if (is_array($this->proxy)) {
        stopCommitProxy($this->proxy);
        $this->proxy = null;
    }

    $setup = $this->setup ?? null;

    if ($setup instanceof Connection) {
        if ($this->documentId !== null) {
            $setup->table('document_versions')->where('document_id', $this->documentId)->delete();
            $setup->table('documents')->where('id', $this->documentId)->delete();
        }

        if ($this->clientId !== null) {
            $setup->table('client_activity_logs')
                ->where('subject_type', (new Client)->getMorphClass())
                ->where('subject_id', $this->clientId)
                ->delete();
            $setup->table('clients')->where('id', $this->clientId)->delete();
        }

        if ($this->userId !== null) {
            $setup->table('model_has_permissions')
                ->where('model_type', User::class)
                ->where('model_id', $this->userId)
                ->delete();
            $setup->table('users')->where('id', $this->userId)->delete();
        }

        if ($this->permissionCreated && $this->permissionId !== null) {
            $setup->table('permissions')->where('id', $this->permissionId)->delete();
        }
    }

    DB::setDefaultConnection($this->originalDefault);
    DB::purge('ambiguous_proxy');
    DB::purge('integration_direct');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    deleteIntegrationDirectory($this->tempRoot);
});

it('conserve la version et le fichier quand le serveur a commité mais que le client a perdu la connexion', function (): void {
    runCommitAmbiguityScenario(
        $this,
        'commit_then_drop',
        true,
        true,
        'documents.store.version_present_after_ambiguous_commit',
    );
});

it('supprime le fichier quand le commit n a pas été effectué', function (): void {
    runCommitAmbiguityScenario($this, 'drop_before_commit', false, false);
});

it('conserve le fichier quand la vérification est impossible', function (): void {
    runCommitAmbiguityScenario(
        $this,
        'drop_and_stop',
        false,
        true,
        'documents.store.orphan_suspected',
    );
});

/**
 * @param  object{setup: Connection, directConfig: array<string, mixed>, userId: int, tempRoot: string}  $test
 */
function runCommitAmbiguityScenario(
    object $test,
    string $mode,
    bool $expectedVersion,
    bool $expectedFile,
    ?string $expectedWarning = null,
): void {
    $setup = $test->setup;
    $clientId = $setup->table('clients')->insertGetId([
        'reference' => 'CLI-'.strtoupper(bin2hex(random_bytes(5))),
        'type' => 'company',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $test->clientId = $clientId;

    $documentId = $setup->table('documents')->insertGetId([
        'client_id' => $clientId,
        'original_name' => 'initial.pdf',
        'title' => 'Document commit ambigu',
        'description' => null,
        'type' => 'contrat',
        'mime_type' => 'application/pdf',
        'status' => 'active',
        'created_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $test->documentId = $documentId;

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

    $proxy = startCommitProxy($mode, $test->directConfig);
    $test->proxy = $proxy;

    try {
        config(['database.connections.ambiguous_proxy' => array_merge($test->directConfig, [
            'host' => '127.0.0.1',
            'port' => $proxy['port'],
            'url' => null,
        ])]);
        DB::purge('ambiguous_proxy');
        DB::setDefaultConnection('ambiguous_proxy');

        $storageRoot = $test->tempRoot.'/storage-'.$mode;
        mkdir($storageRoot, 0700, true);
        config(['filesystems.disks.documents.root' => $storageRoot]);
        Storage::forgetDisk('documents');

        $actor = User::query()->findOrFail($test->userId);
        $document = Document::query()->findOrFail($documentId);

        Log::spy();

        $thrown = null;

        try {
            app(StoreDocumentVersion::class)->handle(
                $actor,
                $document,
                StoreDocumentFixture::pdfUpload('ambiguous.pdf'),
            );
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown)->not->toBeNull()
            ->and($thrown instanceof PDOException || $thrown instanceof QueryException)->toBeTrue();

        $versionExists = $setup->table('document_versions')
            ->where('document_id', $documentId)
            ->where('version_number', 2)
            ->exists();

        expect($versionExists)->toBe($expectedVersion)
            ->and($setup->table('document_versions')
                ->where('document_id', $documentId)
                ->where('version_number', 1)
                ->exists())->toBeTrue()
            ->and(count(glob($storageRoot.'/*/*') ?: []))->toBe($expectedFile ? 1 : 0);

        if ($expectedWarning !== null) {
            Log::shouldHaveReceived('warning')
                ->withArgs(static fn (string $message): bool => $message === $expectedWarning)
                ->once();
        }
    } finally {
        stopCommitProxy($proxy);
        $test->proxy = null;
        DB::setDefaultConnection($test->originalDefault);
        DB::purge('ambiguous_proxy');
        Storage::forgetDisk('documents');

        $setup->table('document_versions')->where('document_id', $documentId)->delete();
        $setup->table('documents')->where('id', $documentId)->delete();
        $setup->table('client_activity_logs')
            ->where('subject_type', (new Client)->getMorphClass())
            ->where('subject_id', $clientId)
            ->delete();
        $setup->table('clients')->where('id', $clientId)->delete();
        $test->documentId = null;
        $test->clientId = null;
    }
}

/**
 * @param  array<string, mixed>  $config
 * @return array{process: resource, pipes: array<int, resource>, port: int}
 */
function startCommitProxy(string $mode, array $config): array
{
    $script = __DIR__.'/Support/mysql-commit-proxy.php';
    $pipes = [];
    $process = proc_open(
        [
            PHP_BINARY,
            $script,
            '--listen-port=0',
            '--upstream-host='.($config['host'] ?? '127.0.0.1'),
            '--upstream-port='.(string) ($config['port'] ?? 3306),
            '--mode='.$mode,
        ],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
        getenv() ?: [],
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Impossible de démarrer le proxy de commit.');
    }

    stream_set_timeout($pipes[1], 10);
    $line = fgets($pipes[1]);

    if ($line === false) {
        $stderr = stream_get_contents($pipes[2]);
        stopCommitProxy(['process' => $process, 'pipes' => $pipes, 'port' => 0]);

        throw new RuntimeException('Le proxy de commit n’a pas démarré : '.$stderr);
    }

    return [
        'process' => $process,
        'pipes' => $pipes,
        'port' => (int) trim($line),
    ];
}

/**
 * @param  array{process: resource, pipes: array<int, resource>, port: int}  $proxy
 */
function stopCommitProxy(array $proxy): void
{
    foreach ($proxy['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }

    if (is_resource($proxy['process'])) {
        proc_terminate($proxy['process']);
        proc_close($proxy['process']);
    }
}

function deleteIntegrationDirectory(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }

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
