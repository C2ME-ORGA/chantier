<?php

use App\Domains\Documents\Actions\SendDueDocumentAlerts;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Notifications\DocumentExpirationAlertNotification;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('n’envoie qu’une seule alerte lorsque plusieurs traitements s’exécutent concurremment sur MariaDB', function (): void {
    if (! function_exists('proc_open')) {
        test()->markTestSkipped('Cette vérification nécessite proc_open.');
    }

    $workerCount = 6;
    $date = '2027-01-01';
    $expiresAt = '2027-01-08';
    $connectionConfig = config('database.connections.'.config('database.default'));
    config(['database.connections.alert_concurrency' => $connectionConfig]);
    DB::purge('alert_concurrency');

    $setup = DB::connection('alert_concurrency');
    $userId = null;
    $clientId = null;
    $documentId = null;
    $settingId = null;
    $permissionId = null;
    $permissionCreated = false;
    $directory = null;
    $processes = [];

    try {
        $permissionId = $setup->table('permissions')
            ->where('name', 'documents.documents.view')
            ->where('guard_name', 'web')
            ->value('id');

        if ($permissionId === null) {
            $permissionId = $setup->table('permissions')->insertGetId([
                'name' => 'documents.documents.view',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $permissionCreated = true;
        }

        $userId = $setup->table('users')->insertGetId([
            'name' => 'Destinataire concurrence alertes',
            'email' => 'alert-concurrency-'.bin2hex(random_bytes(6)).'@example.test',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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
            'category_id' => null,
            'original_name' => 'contrat.pdf',
            'title' => 'Contrat concurrence',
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
            'original_name' => 'contrat.pdf',
            'version_number' => 1,
            'storage_operation_id' => (string) Str::uuid(),
            'storage_name' => 'contrat.pdf',
            'storage_path' => 'contrat/contrat.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1,
            'checksum_sha256' => hash('sha256', 'contrat'),
            'uploaded_by_user_id' => null,
            'issued_at' => null,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $settingId = $setup->table('document_alert_settings')->insertGetId([
            'scope_key' => 'global',
            'category_id' => null,
            'is_enabled' => true,
            'in_app_notifications_enabled' => true,
            'email_notifications_enabled' => false,
            'effective_from' => '2026-12-31',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $setup->table('document_alert_recipients')->insert([
            'document_alert_setting_id' => $settingId,
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $directory = sys_get_temp_dir().'/document-alert-concurrency-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);

        $script = sprintf(
            <<<'PHP'
<?php
require %s;
$app = require %s;
$app->make(%s)->bootstrap();
$summary = $app->make(%s)->handle(new DateTimeImmutable($argv[1]));
echo json_encode([
    'sent' => $summary->sentAlerts,
    'failed' => $summary->failedAlerts,
    'detected' => $summary->detectedAlerts,
]);
PHP,
            var_export(base_path('vendor/autoload.php'), true),
            var_export(base_path('bootstrap/app.php'), true),
            var_export(Kernel::class, true),
            var_export(SendDueDocumentAlerts::class, true),
        );

        $scriptPath = $directory.'/worker.php';
        file_put_contents($scriptPath, $script);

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
        ]);

        for ($index = 0; $index < $workerCount; $index++) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $scriptPath, $date],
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

        $totalSent = 0;
        $totalFailed = 0;

        foreach ($processes as $worker) {
            $stdout = stream_get_contents($worker['pipes'][1]);
            $stderr = stream_get_contents($worker['pipes'][2]);
            fclose($worker['pipes'][1]);
            fclose($worker['pipes'][2]);

            $exitCode = proc_close($worker['process']);

            expect($exitCode)->toBe(0, (string) $stderr);

            $result = json_decode(trim((string) $stdout), true, 512, JSON_THROW_ON_ERROR);

            $totalSent += (int) $result['sent'];
            $totalFailed += (int) $result['failed'];
        }

        $emissions = $setup->table('document_alert_emissions')
            ->where('document_id', $documentId)
            ->get();

        expect($totalSent)->toBe(1)
            ->and($totalFailed)->toBe(0)
            ->and($emissions)->toHaveCount(1)
            ->and($emissions->first()->status)->toBe(DocumentAlertEmissionStatus::Sent->value)
            ->and((int) $emissions->first()->attempts)->toBe(1)
            ->and($emissions->first()->claim_token)->toBeNull()
            ->and($emissions->first()->lease_expires_at)->toBeNull()
            ->and($setup->table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $userId)
                ->where('type', DocumentExpirationAlertNotification::class)
                ->count())->toBe(1);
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

        if ($userId !== null) {
            $setup->table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $userId)
                ->delete();
        }

        if ($userId !== null) {
            $setup->table('document_alert_emissions')->where('user_id', $userId)->delete();
        }

        if ($settingId !== null) {
            $setup->table('document_alert_recipients')
                ->where('document_alert_setting_id', $settingId)
                ->delete();
            $setup->table('document_alert_rules')
                ->where('document_alert_setting_id', $settingId)
                ->delete();
            $setup->table('document_alert_settings')->where('id', $settingId)->delete();
        }

        if ($documentId !== null) {
            $setup->table('document_versions')->where('document_id', $documentId)->delete();
            $setup->table('documents')->where('id', $documentId)->delete();
        }

        if ($clientId !== null) {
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

        DB::purge('alert_concurrency');

        if ($directory !== null && is_dir($directory)) {
            foreach (glob($directory.'/*') ?: [] as $path) {
                unlink($path);
            }

            rmdir($directory);
        }
    }
});
