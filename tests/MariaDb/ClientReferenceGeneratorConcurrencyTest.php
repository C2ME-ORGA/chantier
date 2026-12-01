<?php

use App\\Domains\\Clients\\Services\\ClientReferenceGenerator;
use Illuminate\\Support\\Facades\\DB;

it('generates unique sequential references across concurrent MariaDB processes', function (): void {
    if (! function_exists('pcntl_fork') || ! function_exists('pcntl_waitpid')) {
        test()->markTestSkipped('Cette vérification nécessite l’extension PHP pcntl.');
    }

    $workerCount = 8;
    $initialValue = (int) DB::table('client_reference_sequences')
        ->where('name', 'client')
        ->value('next_value');

    $directory = sys_get_temp_dir().'/client-reference-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700, true);

    $barrier = $directory.'/start';
    $children = [];

    try {
        for ($index = 0; $index < $workerCount; $index++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('Impossible de créer un processus de test concurrent.');
            }

            if ($pid === 0) {
                try {
                    while (! is_file($barrier)) {
                        usleep(1_000);
                    }

                    // Use a fresh PDO connection without closing the parent's inherited socket.
                    $workerConnection = config('database.connections.'.config('database.default'));
                    config(['database.connections.reference_worker' => $workerConnection]);
                    DB::purge('reference_worker');
                    DB::setDefaultConnection('reference_worker');

                    $reference = (new ClientReferenceGenerator)->generate();
                    file_put_contents($directory.'/worker-'.$index, $reference);
                    exit(0);
                } catch (Throwable $exception) {
                    file_put_contents($directory.'/worker-'.$index, 'ERROR: '.$exception->getMessage());
                    exit(1);
                }
            }

            $children[] = $pid;
        }

        file_put_contents($barrier, 'go');

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);

            expect(pcntl_wifexited($status))->toBeTrue()
                ->and(pcntl_wexitstatus($status))->toBe(0);
        }

        $references = [];

        for ($index = 0; $index < $workerCount; $index++) {
            $resultPath = $directory.'/worker-'.$index;

            expect(is_file($resultPath))->toBeTrue();

            $references[] = file_get_contents($resultPath);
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
        // Child processes commit independently of the test transaction.
        // Restore the shared sequence through a dedicated, non-transactional connection.
        $connectionConfig = config('database.connections.'.config('database.default'));
        config(['database.connections.reference_cleanup' => $connectionConfig]);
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
