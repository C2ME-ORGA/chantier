<?php

use PDO;

test('les migrations CHAN-52 sont réversibles sur SQLite', function (): void {
    if (! function_exists('proc_open')) {
        test()->markTestSkipped('Cette vérification nécessite proc_open.');
    }

    $directory = sys_get_temp_dir().'/client-tracking-migration-'.bin2hex(random_bytes(8));

    if (! mkdir($directory, 0700, true) && ! is_dir($directory)) {
        throw new RuntimeException('Impossible de créer le répertoire de test des migrations.');
    }

    $database = $directory.'/database.sqlite';
    touch($database);
    $pdo = null;

    $environment = array_merge(getenv() ?: [], [
        'APP_ENV' => 'testing',
        'APP_KEY' => (string) config('app.key'),
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $database,
        'DB_URL' => '',
    ]);

    $runArtisan = static function (array $arguments) use ($environment): array {
        $pipes = [];
        $process = proc_open(
            array_merge([PHP_BINARY, base_path('artisan')], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            $environment,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Impossible de démarrer la commande Artisan de test.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [$exitCode, $stdout, $stderr];
    };

    try {
        [$exitCode, , $stderr] = $runArtisan(['migrate', '--force', '--no-interaction']);
        expect($exitCode)->toBe(0, $stderr);

        $pdo = new PDO('sqlite:'.$database);
        $columnsBeforeRollback = $pdo->query('pragma table_info(clients)')->fetchAll(PDO::FETCH_ASSOC);
        $tablesBeforeRollback = $pdo->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

        expect(collect($columnsBeforeRollback)->pluck('name')->all())
            ->toContain('merged_into_client_id', 'merged_at')
            ->and($tablesBeforeRollback)->toContain('client_activity_logs', 'client_duplicate_candidates');

        [$exitCode, $stdout, $stderr] = $runArtisan(['migrate:rollback', '--step=3', '--force', '--no-interaction']);
        expect($exitCode)->toBe(0, $stderr)
            ->and($stdout)->toContain('2026_12_04_100000_add_merge_tracking_to_clients_table')
            ->and($stdout)->toContain('2026_12_04_100100_create_client_activity_logs_table')
            ->and($stdout)->toContain('2026_12_04_100200_create_client_duplicate_candidates_table');

        $columnsAfterRollback = $pdo->query('pragma table_info(clients)')->fetchAll(PDO::FETCH_ASSOC);
        $tablesAfterRollback = $pdo->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

        expect(collect($columnsAfterRollback)->pluck('name')->all())
            ->not->toContain('merged_into_client_id', 'merged_at')
            ->and($tablesAfterRollback)->not->toContain('client_activity_logs', 'client_duplicate_candidates');

        [$exitCode, , $stderr] = $runArtisan(['migrate', '--force', '--no-interaction']);
        expect($exitCode)->toBe(0, $stderr);

        $tablesAfterReapply = $pdo->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        expect($tablesAfterReapply)->toContain('client_activity_logs', 'client_duplicate_candidates');

    } finally {
        $pdo = null;

        foreach (glob($directory.'/*') ?: [] as $path) {
            unlink($path);
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});
