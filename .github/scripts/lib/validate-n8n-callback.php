<?php

declare(strict_types=1);

$payload = json_decode((string) file_get_contents('php://stdin'), true);
if (! is_array($payload)) {
    fwrite(STDERR, "Payload callback JSON invalide.\\n");
    exit(1);
}

$required = ['schema_version', 'event', 'correlation_id', 'environment', 'repository', 'tag', 'commit_sha', 'github_run_id', 'github_run_attempt', 'status', 'summary'];
foreach ($required as $key) {
    if (! array_key_exists($key, $payload)) {
        fwrite(STDERR, "Champ callback absent : {$key}\\n");
        exit(1);
    }
}

$environment = $payload['environment'] ?? null;
$tagPattern = $environment === 'staging'
    ? '/^v[0-9]+\\.[0-9]+\\.[0-9]+-rc\\.[1-9][0-9]*$/'
    : '/^v[0-9]+\\.[0-9]+\\.[0-9]+$/';

$valid = ($payload['schema_version'] ?? null) === 1
    && ($payload['event'] ?? null) === 'n8n_deployment_completed'
    && ($payload['repository'] ?? null) === 'C2ME-ORGA/chantier'
    && in_array($environment, ['staging', 'production'], true)
    && in_array($payload['status'] ?? null, ['success', 'failure'], true)
    && is_string($payload['correlation_id'] ?? null)
    && preg_match('/^C2ME-ORGA\\/chantier:(staging|production):[0-9]+:[1-9][0-9]*$/', $payload['correlation_id']) === 1
    && is_string($payload['commit_sha'] ?? null)
    && preg_match('/^[0-9a-f]{40}$/', $payload['commit_sha']) === 1
    && is_string($payload['github_run_id'] ?? null)
    && preg_match('/^[0-9]+$/', $payload['github_run_id']) === 1
    && is_int($payload['github_run_attempt'] ?? null)
    && $payload['github_run_attempt'] > 0
    && is_string($payload['tag'] ?? null)
    && preg_match($tagPattern, $payload['tag']) === 1
    && is_string($payload['summary'] ?? null)
    && strlen($payload['summary']) <= 1000;

if (! $valid) {
    fwrite(STDERR, "Payload callback n8n invalide.\\n");
    exit(1);
}

$expectedCorrelation = sprintf(
    'C2ME-ORGA/chantier:%s:%s:%d',
    $environment,
    $payload['github_run_id'],
    $payload['github_run_attempt'],
);
if ($payload['correlation_id'] !== $expectedCorrelation) {
    fwrite(STDERR, "Correlation ID incohérent avec le run source.\\n");
    exit(1);
}

echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
