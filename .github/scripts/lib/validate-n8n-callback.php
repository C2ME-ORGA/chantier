<?php

declare(strict_types=1);

$payload = json_decode((string) file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);

function is_valid_utc_timestamp(mixed $value): bool
{
    if (! is_string($value) || preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/', $value) !== 1) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d\\TH:i:s\\Z') === $value;
}
if (! is_array($payload)) {
    fwrite(STDERR, "Payload callback JSON invalide.\\n");
    exit(1);
}

$required = [
    'schema_version', 'event', 'correlation_id', 'environment', 'repository',
    'tag', 'commit_sha', 'github_run_id', 'github_run_attempt', 'status', 'summary',
];
if (($payload['environment'] ?? null) === 'staging' && ($payload['status'] ?? null) === 'success') {
    $required = array_merge($required, [
        'tree_sha', 'artifact_id', 'artifact_name', 'package_key',
        'package_version_id', 'checksum_key', 'checksum_version_id', 'sha256',
        'size_bytes', 'deployment_completed_at',
    ]);
}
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
    && ($environment !== 'staging' || ($payload['status'] !== 'success' || (is_string($payload['tree_sha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/', $payload['tree_sha']) === 1)))
    && is_string($payload['github_run_id'] ?? null)
    && preg_match('/^[0-9]+$/', $payload['github_run_id']) === 1
    && is_int($payload['github_run_attempt'] ?? null)
    && $payload['github_run_attempt'] > 0
    && is_string($payload['tag'] ?? null)
    && preg_match($tagPattern, $payload['tag']) === 1
    && ($environment !== 'staging' || ($payload['status'] !== 'success' || (
        is_string($payload['artifact_id'] ?? null)
        && preg_match('/^[0-9]+$/', $payload['artifact_id']) === 1
        && ($payload['artifact_name'] ?? null) === 'chantier-package-'.$payload['tag']
        && is_string($payload['package_version_id'] ?? null)
        && $payload['package_version_id'] !== ''
        && $payload['package_version_id'] !== 'null'
        && is_string($payload['checksum_version_id'] ?? null)
        && $payload['checksum_version_id'] !== ''
        && $payload['checksum_version_id'] !== 'null'
        && is_string($payload['sha256'] ?? null)
        && preg_match('/^[0-9a-f]{64}$/', $payload['sha256']) === 1
        && is_int($payload['size_bytes'] ?? null)
        && $payload['size_bytes'] > 0
        && is_valid_utc_timestamp($payload['deployment_completed_at'] ?? null)
    )))
    && is_string($payload['summary'] ?? null)
    && strlen($payload['summary']) <= 1000;

$expectedCorrelation = sprintf(
    'C2ME-ORGA/chantier:%s:%s:%d',
    $environment ?? '',
    $payload['github_run_id'] ?? '',
    $payload['github_run_attempt'] ?? 0,
);
$prefix = sprintf(
    'chantier/releases/%s/%s/%s-%s',
    $payload['tag'] ?? '',
    $payload['commit_sha'] ?? '',
    $payload['github_run_id'] ?? '',
    $payload['github_run_attempt'] ?? '',
);
$valid = $valid
    && $payload['correlation_id'] === $expectedCorrelation;
if ($environment === 'staging' && ($payload['status'] ?? null) === 'success') {
    $valid = $valid
        && ($payload['package_key'] ?? null) === $prefix.'/package.tar.gz'
        && ($payload['checksum_key'] ?? null) === $prefix.'/package.tar.gz.sha256';
}

if (! $valid) {
    fwrite(STDERR, "Payload callback n8n invalide ou non canonique.\\n");
    exit(1);
}

// GITHUB_OUTPUT consumes this summary in a fixed-delimiter multiline block.
// Normalize all control characters to spaces so callback content cannot inject
// additional output variables or terminate that block.
$payload['summary'] = trim((string) preg_replace('/[\\x00-\\x1F\\x7F]+/u', ' ', $payload['summary']));

echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
