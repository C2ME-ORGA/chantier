<?php

declare(strict_types=1);

/**
 * Minimal MySQL/MariaDB TCP proxy used by the commit-ambiguity integration test.
 *
 * Modes:
 * - commit_then_drop: forward the first COMMIT, wait for the server response,
 *   then close the client without forwarding the response. The server commits;
 *   the client observes a lost connection.
 * - drop_before_commit: close the client without forwarding the first COMMIT.
 *   The server rolls back when the connection disappears.
 * - drop_and_stop: same as drop_before_commit, then stop listening so the
 *   verification connection cannot be established.
 *
 * Subsequent client connections are forwarded normally, which lets the
 * presence checker verify the version after an ambiguous commit.
 */
$options = getopt('', [
    'listen-port:',
    'upstream-host:',
    'upstream-port:',
    'mode:',
]);

$listenPort = (int) ($options['listen-port'] ?? 0);
$upstreamHost = (string) ($options['upstream-host'] ?? '127.0.0.1');
$upstreamPort = (int) ($options['upstream-port'] ?? 3306);
$mode = (string) ($options['mode'] ?? 'commit_then_drop');

if (! in_array($mode, ['commit_then_drop', 'drop_before_commit', 'drop_and_stop'], true)) {
    fwrite(STDERR, "Mode inconnu : {$mode}\n");
    exit(1);
}

$listener = @stream_socket_server("tcp://127.0.0.1:{$listenPort}", $errorCode, $errorMessage);

if ($listener === false) {
    fwrite(STDERR, "Écoute impossible : {$errorMessage}\n");
    exit(1);
}

$listenerName = stream_socket_get_name($listener, false);
$boundPort = (int) substr((string) strrchr((string) $listenerName, ':'), 1);

fwrite(STDOUT, $boundPort.PHP_EOL);
fflush(STDOUT);

$modeUsed = false;

while (true) {
    $client = @stream_socket_accept($listener, 60);

    if ($client === false) {
        continue;
    }

    $upstream = @stream_socket_client(
        "tcp://{$upstreamHost}:{$upstreamPort}",
        $upstreamErrorCode,
        $upstreamErrorMessage,
        5,
    );

    if ($upstream === false) {
        fwrite(STDERR, "Connexion amont impossible : {$upstreamErrorMessage}\n");
        @fclose($client);

        continue;
    }

    $stop = handle_client($client, $upstream, $mode, $modeUsed);

    @fclose($client);
    @fclose($upstream);

    if ($stop) {
        break;
    }
}

@fclose($listener);

exit(0);

function handle_client($client, $upstream, string $mode, bool &$modeUsed): bool
{
    $dropState = [
        'active' => false,
        'buffer' => '',
    ];

    while (true) {
        $read = [$client, $upstream];
        $write = null;
        $except = null;

        $selected = @stream_select($read, $write, $except, 30);

        if ($selected === false) {
            return false;
        }

        if ($selected === 0) {
            continue;
        }

        foreach ($read as $stream) {
            if ($stream === $upstream) {
                $data = @fread($upstream, 65536);

                if ($data === false || $data === '') {
                    return false;
                }

                if ($dropState['active']) {
                    $dropState['buffer'] .= $data;

                    if (packet_complete($dropState['buffer'])) {
                        return $mode === 'drop_and_stop';
                    }

                    continue;
                }

                @fwrite($client, $data);

                continue;
            }

            $packet = read_packet($client);

            if ($packet === null) {
                return false;
            }

            $payload = substr($packet, 4);
            $command = $payload === '' ? null : ord($payload[0]);
            $sql = $command === 0x03 ? strtoupper(trim(substr($payload, 1))) : null;
            $isCommit = $sql === 'COMMIT' || $sql === 'COMMIT;';

            if ($isCommit && ! $modeUsed && $mode !== 'pass') {
                $modeUsed = true;

                if ($mode === 'commit_then_drop') {
                    @fwrite($upstream, $packet);
                    $dropState['active'] = true;

                    continue;
                }

                return $mode === 'drop_and_stop';
            }

            @fwrite($upstream, $packet);
        }
    }
}

function read_packet($socket): ?string
{
    $header = read_exact($socket, 4);

    if ($header === null) {
        return null;
    }

    $length = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
    $payload = read_exact($socket, $length);

    return $payload === null ? null : $header.$payload;
}

function read_exact($socket, int $length): ?string
{
    $data = '';

    while (strlen($data) < $length) {
        $chunk = @fread($socket, $length - strlen($data));

        if ($chunk === false || $chunk === '') {
            return null;
        }

        $data .= $chunk;
    }

    return $data;
}

function packet_complete(string $buffer): bool
{
    if (strlen($buffer) < 4) {
        return false;
    }

    $length = ord($buffer[0]) | (ord($buffer[1]) << 8) | (ord($buffer[2]) << 16);

    return strlen($buffer) >= 4 + $length;
}
