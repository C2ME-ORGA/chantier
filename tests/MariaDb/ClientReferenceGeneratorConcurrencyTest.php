<?php

use App\Domains\Clients\Services\ClientReferenceGenerator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

it('generates unique sequential references across concurrent MariaDB processes', function (): void {
    if (! function_exists('proc_open')) {
        test()->markTestSkipped('Cette vérification nécessite proc_open.');
    }

    $workerCount = 8;
    $initialValue = (int) DB::table('client_reference_sequences')
        ->where('name', 'client')
        ->value('next_value');

    $connection = config('database.connections.'.config('database.default'));
    $environment = getenv() ?: [];
    $environment = array_merge($environment, [
        'APP_ENV' => 'testing',
        'APP_KEY' => (string) config('app.key'),
        'DB_CONNECTION' => (string) config('database.default'),
        'DB_HOST' => (string) ($connection['host'] ?? '127.0.0.1'),
        'DB_PORT' => (string) ($connection['port'] ?? 3306),
        'DB_DATABASE' => (string) $connection['database'],
        'DB_USERNAME' => (string) $connection['username'],
        'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
        'DB_URL' => '',
    ]);

    $directory = sys_get_temp_dir().'/client-reference-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700, true);

    $processes = [];

    $script = sprintf(
        <<<'PHP'
<?php
require %s;
$app = require %s;
$kernel = $app->make(%s);
$kernel->bootstrap();
$generator = $app->make(%s);
echo $generator->generate();
PHP,
        var_export(base_path('vendor/autoload.php'), true),
        var_export(base_path('bootstrap/app.php'), true),
        var_export(Kernel::class, true),
        var_export(ClientReferenceGenerator::class, true),
    );

    $scriptPath = $directory.'/worker.php';
    file_put_contents($scriptPath, $script);

    try {
        for ($index = 0; $index < $workerCount; $index++) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $scriptPath],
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

        $references = [];

        foreach ($processes as $worker) {
            $stdout = stream_get_contents($worker['pipes'][1]);
            $stderr = stream_get_contents($worker['pipes'][2]);
            fclose($worker['pipes'][1]);
            fclose($worker['pipes'][2]);

            $exitCode = proc_close($worker['process']);

            expect($exitCode)->toBe(0, $stderr);
            $references[] = trim($stdout);
        }

        sort($references);

        $expected = [];

        for ($value = $initialValue; $value < $initialValue + $workerCount; $value++) {
            $expected[] = 'CLI-'.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
        }

        sort($expected);

        expect($references)->toBe($expected)
            ->and(array_unique($references))->toHaveCount($workerCount);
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

        // Child processes commit independently of the test transaction.
        // Restore the shared sequence through a dedicated, non-transactional connection.
        config(['database.connections.reference_cleanup' => $connection]);
        DB::purge('reference_cleanup');

        DB::connection('reference_cleanup')
            ->table('client_reference_sequences')
            ->where('name', 'client')
            ->update(['next_value' => $initialValue]);

        DB::purge('reference_cleanup');

        foreach (glob($directory.'/*') ?: [] as $path) {
            unlink($path);
        }

        rmdir($directory);
    }
});
