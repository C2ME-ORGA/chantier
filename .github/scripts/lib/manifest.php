<?php

declare(strict_types=1);

/**
 * Lecture, écriture et validation des manifestes JSON de déploiement.
 *
 * Le schéma v2 identifie le paquet par son empreinte et sa référence OVH S3.
 * La référence GitHub Actions est conservée temporairement comme mécanisme de
 * transition ; elle ne constitue jamais l'identité durable du paquet.
 *
 * Usage :
 *   php manifest.php create <fichier> [cle.pointee=valeur...]
 *   php manifest.php get <fichier> <cle.pointee>
 *   php manifest.php validate <fichier>
 */

const MANIFEST_SCHEMA_VERSION = '2';
const OVH_S3_ENDPOINT = 'https://s3.eu-west-par.io.cloud.ovh.net';
const OVH_S3_REGION = 'eu-west-par';
const OVH_S3_BUCKET = 'c2me-chantier-deployments';
const VERSION_STABLE_PATTERN = '/^v(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)$/';
const VERSION_RC_PATTERN = '/^v(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)-rc\\.([1-9][0-9]*)$/';
const UTC_DATE_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/';

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");

    exit(1);
}

/**
 * @return array<string, mixed>
 */
function read_manifest(string $file): array
{
    if (! is_file($file) || ! is_readable($file)) {
        fail("Manifeste introuvable ou illisible : {$file}");
    }

    try {
        $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fail("Manifeste JSON invalide ({$file}) : {$exception->getMessage()}");
    }

    if (! is_array($decoded) || array_is_list($decoded)) {
        fail("Le manifeste {$file} doit contenir un objet JSON.");
    }

    return $decoded;
}

/**
 * @param  array<string, mixed>  $data
 * @param  array<int, string>  $keys
 */
function write_path(array &$data, array $keys, string $value): void
{
    $last = array_pop($keys);
    $cursor = &$data;

    foreach ($keys as $key) {
        if (! isset($cursor[$key]) || ! is_array($cursor[$key])) {
            $cursor[$key] = [];
        }

        $cursor = &$cursor[$key];
    }

    $cursor[$last] = $value;
}

/**
 * @return array<int, string>
 */
function split_path(string $path): array
{
    if ($path === '') {
        fail('Clé de manifeste vide.');
    }

    $keys = explode('.', $path);

    foreach ($keys as $key) {
        if ($key === '') {
            fail("Clé de manifeste invalide : {$path}");
        }
    }

    return $keys;
}

/**
 * @param  array<string, mixed>  $data
 * @param  array<int, string>  $keys
 */
function read_path(array $data, array $keys): mixed
{
    $cursor = $data;

    foreach ($keys as $key) {
        if (! is_array($cursor) || ! array_key_exists($key, $cursor)) {
            fail('Clé de manifeste absente : '.implode('.', $keys));
        }

        $cursor = $cursor[$key];
    }

    return $cursor;
}

/**
 * @param  array<string, mixed>  $data
 * @return array{0: bool, 1: mixed}
 */
function lookup(array $data, string $path): array
{
    $cursor = $data;

    foreach (split_path($path) as $key) {
        if (! is_array($cursor) || ! array_key_exists($key, $cursor)) {
            return [false, null];
        }

        $cursor = $cursor[$key];
    }

    return [true, $cursor];
}

/**
 * @param  array<string, mixed>  $data
 */
function require_object(array $data, string $path): array
{
    [$found, $value] = lookup($data, $path);

    if (! $found) {
        fail("Champ obligatoire absent du manifeste : {$path}");
    }

    if (! is_array($value) || array_is_list($value)) {
        fail("Type invalide pour {$path} : objet JSON attendu");
    }

    return $value;
}

/**
 * @param  array<string, mixed>  $object
 * @param  array<int, string>  $allowed
 */
function assert_allowed_keys(array $object, string $path, array $allowed): void
{
    $unknown = array_diff(array_keys($object), $allowed);

    if ($unknown !== []) {
        fail("Champ(s) non autorisé(s) dans {$path} : ".implode(', ', $unknown));
    }
}

/**
 * @param  array<string, mixed>  $data
 */
function require_string(array $data, string $path): string
{
    [$found, $value] = lookup($data, $path);

    if (! $found) {
        fail("Champ obligatoire absent du manifeste : {$path}");
    }

    if (! is_string($value)) {
        fail("Type invalide pour {$path} : chaîne de caractères attendue");
    }

    if (trim($value) === '') {
        fail("Champ obligatoire vide dans le manifeste : {$path}");
    }

    return $value;
}

/**
 * @param  array<string, mixed>  $data
 */
function require_pattern(array $data, string $path, string $pattern, string $label): string
{
    $value = require_string($data, $path);

    if (! preg_match($pattern, $value)) {
        fail("Format invalide pour {$path} : {$label} attendu, reçu '{$value}'");
    }

    return $value;
}

/**
 * @param  array<string, mixed>  $data
 */
function require_digits(array $data, string $path): string
{
    return require_pattern($data, $path, '/^[0-9]+$/', 'identifiant numérique');
}

/**
 * @param  array<string, mixed>  $data
 */
function require_positive_integer(array $data, string $path): int
{
    $value = require_pattern($data, $path, '/^[1-9][0-9]*$/', 'entier strictement positif');

    if (filter_var($value, FILTER_VALIDATE_INT) === false) {
        fail("Valeur hors limites pour {$path} : entier attendu");
    }

    return (int) $value;
}

/**
 * @param  array<string, mixed>  $data
 * @param  array<int, string>  $allowed
 */
function require_enum(array $data, string $path, array $allowed): string
{
    $value = require_string($data, $path);

    if (! in_array($value, $allowed, true)) {
        fail("Valeur invalide pour {$path} : '{$value}' (attendu : ".implode(', ', $allowed).')');
    }

    return $value;
}

/**
 * @param  array<string, mixed>  $data
 */
function require_utc_date(array $data, string $path): string
{
    $value = require_pattern($data, $path, UTC_DATE_PATTERN, 'date UTC ISO 8601');

    $parsed = DateTimeImmutable::createFromFormat('Y-m-d\\TH:i:s\\Z', $value, new DateTimeZone('UTC'));

    if ($parsed === false || $parsed->format('Y-m-d\\TH:i:s\\Z') !== $value) {
        fail("Date invalide pour {$path} : {$value}");
    }

    return $value;
}

/**
 * @param  array<string, mixed>  $data
 */
function validate_manifest(array $data): void
{
    assert_allowed_keys($data, 'manifest', [
        'schema_version',
        'environment',
        'version',
        'tag',
        'channel',
        'commit_sha',
        'tree_sha',
        'workflow',
        'package',
        'storage',
        'github_artifact',
        'deployment',
        'staging',
        'created_at',
    ]);

    $schemaVersion = require_string($data, 'schema_version');

    if ($schemaVersion !== MANIFEST_SCHEMA_VERSION) {
        fail("Version de schéma non supportée : {$schemaVersion} (attendu : ".MANIFEST_SCHEMA_VERSION.')');
    }

    $environment = require_enum($data, 'environment', ['staging', 'production']);
    $channel = require_enum($data, 'channel', ['rc', 'stable']);
    $version = require_string($data, 'version');

    if ($channel === 'rc' && ! preg_match(VERSION_RC_PATTERN, $version)) {
        fail("Version de release candidate invalide : {$version}");
    }

    if ($channel === 'stable' && ! preg_match(VERSION_STABLE_PATTERN, $version)) {
        fail("Version stable invalide : {$version}");
    }

    if (($environment === 'staging') !== ($channel === 'rc')) {
        fail("Canal {$channel} incohérent pour l'environnement {$environment}");
    }

    if (require_string($data, 'tag') !== $version) {
        fail('Tag incohérent : il doit correspondre à la version.');
    }

    $commitSha = require_pattern($data, 'commit_sha', '/^[0-9a-f]{40}$/', 'SHA Git de 40 caractères hexadécimaux');
    $treeSha = require_pattern($data, 'tree_sha', '/^[0-9a-f]{40}$/', 'SHA Git de 40 caractères hexadécimaux');

    $workflow = require_object($data, 'workflow');
    assert_allowed_keys($workflow, 'workflow', ['name', 'run_id', 'run_attempt']);

    $workflowName = require_enum($data, 'workflow.name', ['deploy-staging', 'deploy-production']);

    if (($environment === 'staging') !== ($workflowName === 'deploy-staging')) {
        fail("Workflow {$workflowName} incohérent pour l'environnement {$environment}");
    }

    $workflowRunId = require_digits($data, 'workflow.run_id');
    $workflowRunAttempt = require_positive_integer($data, 'workflow.run_attempt');

    $package = require_object($data, 'package');
    assert_allowed_keys($package, 'package', [
        'version', 'commit_sha', 'tree_sha', 'filename', 'sha256', 'size_bytes',
        'checksum_filename', 'workflow_run_id', 'workflow_run_attempt',
    ]);

    $packageVersion = require_string($data, 'package.version');
    $packageCommit = require_pattern($data, 'package.commit_sha', '/^[0-9a-f]{40}$/', 'SHA Git de 40 caractères hexadécimaux');
    $packageTree = require_pattern($data, 'package.tree_sha', '/^[0-9a-f]{40}$/', 'SHA Git de 40 caractères hexadécimaux');
    $filename = require_string($data, 'package.filename');

    if ($filename !== 'package.tar.gz') {
        fail("Nom de paquet invalide : {$filename}");
    }

    require_pattern($data, 'package.sha256', '/^[0-9a-f]{64}$/', 'empreinte SHA-256 de 64 caractères hexadécimaux');
    require_positive_integer($data, 'package.size_bytes');

    if (require_string($data, 'package.checksum_filename') !== 'package.tar.gz.sha256') {
        fail('Nom de fichier checksum invalide.');
    }

    $packageRunId = require_digits($data, 'package.workflow_run_id');
    $packageRunAttempt = require_positive_integer($data, 'package.workflow_run_attempt');

    $storage = require_object($data, 'storage');
    assert_allowed_keys($storage, 'storage', [
        'provider', 'endpoint', 'bucket', 'region', 'package_key',
        'package_version_id', 'checksum_key', 'manifest_key',
    ]);

    if (require_string($data, 'storage.provider') !== 'ovh-s3') {
        fail('Fournisseur de stockage non autorisé : ovh-s3 attendu.');
    }

    if (require_string($data, 'storage.endpoint') !== OVH_S3_ENDPOINT) {
        fail('Endpoint OVH Object Storage inattendu.');
    }

    if (require_string($data, 'storage.bucket') !== OVH_S3_BUCKET) {
        fail('Bucket OVH Object Storage inattendu.');
    }

    if (require_string($data, 'storage.region') !== OVH_S3_REGION) {
        fail('Région OVH Object Storage inattendue.');
    }

    $packageKey = require_string($data, 'storage.package_key');
    $expectedDirectory = "chantier/releases/{$packageVersion}/{$packageCommit}/{$packageRunId}-{$packageRunAttempt}";
    $expectedPackageKey = "{$expectedDirectory}/package.tar.gz";

    if ($packageKey !== $expectedPackageKey) {
        fail('Clé S3 du paquet non conforme à la convention immuable attendue.');
    }

    require_string($data, 'storage.package_version_id');

    if (require_string($data, 'storage.checksum_key') !== "{$expectedDirectory}/package.tar.gz.sha256") {
        fail('Clé S3 du checksum incohérente avec celle du paquet.');
    }

    $manifestKey = require_string($data, 'storage.manifest_key');

    if ($environment === 'staging') {
        if ($packageVersion !== $version || $packageCommit !== $commitSha || $packageTree !== $treeSha) {
            fail('La provenance du paquet doit correspondre au commit et à la version staging.');
        }

        if ($packageRunId !== $workflowRunId || $packageRunAttempt !== (string) $workflowRunAttempt) {
            fail('Le run de fabrication du paquet doit correspondre au workflow staging.');
        }

        if ($manifestKey !== "{$expectedDirectory}/staging-manifest.json") {
            fail('Clé S3 du manifeste staging invalide.');
        }

        if (array_key_exists('staging', $data)) {
            fail('La section staging est interdite dans un manifeste staging.');
        }
    } else {
        if ($manifestKey !== "chantier/releases/{$version}/production/{$workflowRunId}-{$workflowRunAttempt}/production-manifest.json") {
            fail('Clé S3 du manifeste production invalide.');
        }

        $staging = require_object($data, 'staging');
        assert_allowed_keys($staging, 'staging', [
            'candidate_tag', 'commit_sha', 'tree_sha', 'run_id', 'run_attempt',
            'manifest_key', 'manifest_version_id', 'package_key', 'package_version_id', 'package_sha256',
        ]);

        $candidate = require_pattern($data, 'staging.candidate_tag', VERSION_RC_PATTERN, 'tag de release candidate');
        $baseVersion = preg_replace('/-rc\\.[0-9]+$/', '', $candidate);

        if ($baseVersion !== $version) {
            fail("La candidate {$candidate} ne correspond pas à la version stable {$version}");
        }

        $stagingCommit = require_pattern($data, 'staging.commit_sha', '/^[0-9a-f]{40}$/', 'SHA Git de 40 caractères hexadécimaux');
        $stagingTree = require_pattern($data, 'staging.tree_sha', '/^[0-9a-f]{40}$/', 'SHA Git de 40 caractères hexadécimaux');
        $stagingRunId = require_digits($data, 'staging.run_id');
        $stagingRunAttempt = require_positive_integer($data, 'staging.run_attempt');

        if ($stagingTree !== $treeSha || $packageTree !== $stagingTree || $packageCommit !== $stagingCommit) {
            fail('La provenance du paquet staging ne correspond pas à l’arbre Git de la release stable.');
        }

        if ($packageVersion !== $candidate || $packageRunId !== $stagingRunId || $packageRunAttempt !== (string) $stagingRunAttempt) {
            fail('La provenance du paquet ne correspond pas à la candidate staging.');
        }

        if (require_string($data, 'staging.package_key') !== $packageKey
            || require_string($data, 'staging.package_version_id') !== require_string($data, 'storage.package_version_id')
            || require_string($data, 'staging.package_sha256') !== require_string($data, 'package.sha256')) {
            fail('La référence du paquet de production doit être identique à celle validée en staging.');
        }

        $expectedStagingDirectory = "chantier/releases/{$candidate}/{$stagingCommit}/{$stagingRunId}-{$stagingRunAttempt}";

        if (require_string($data, 'staging.manifest_key') !== "{$expectedStagingDirectory}/staging-manifest.json") {
            fail('Clé S3 du manifeste staging référencé invalide.');
        }

        require_string($data, 'staging.manifest_version_id');

        if (require_digits($data, 'github_artifact.run_id') !== $stagingRunId
            || require_positive_integer($data, 'github_artifact.run_attempt') !== $stagingRunAttempt) {
            fail('La référence temporaire GitHub doit pointer vers le run de staging.');
        }
    }

    $githubArtifact = require_object($data, 'github_artifact');
    assert_allowed_keys($githubArtifact, 'github_artifact', ['name', 'id', 'run_id', 'run_attempt']);

    $artifactName = require_string($data, 'github_artifact.name');

    if ($artifactName !== "chantier-package-{$packageVersion}") {
        fail("Nom d'artefact GitHub incohérent avec la version du paquet : {$artifactName}");
    }

    require_digits($data, 'github_artifact.id');

    if ($environment === 'staging') {
        if (require_digits($data, 'github_artifact.run_id') !== $workflowRunId
            || require_positive_integer($data, 'github_artifact.run_attempt') !== $workflowRunAttempt) {
            fail('La référence temporaire GitHub doit correspondre au workflow staging.');
        }
    }

    $deployment = require_object($data, 'deployment');
    assert_allowed_keys($deployment, 'deployment', ['environment', 'status', 'run_id', 'run_attempt', 'job', 'completed_at']);

    if (require_string($data, 'deployment.environment') !== $environment) {
        fail('Environnement du déploiement incohérent avec le manifeste.');
    }

    if (require_enum($data, 'deployment.status', ['success']) !== 'success') {
        fail('Seul un déploiement réussi peut être publié dans un manifeste.');
    }

    if (require_digits($data, 'deployment.run_id') !== $workflowRunId
        || require_positive_integer($data, 'deployment.run_attempt') !== $workflowRunAttempt) {
        fail('Le déploiement doit correspondre au workflow courant.');
    }

    if (require_enum($data, 'deployment.job', ['deploy']) !== 'deploy') {
        fail('Job de déploiement invalide.');
    }

    require_utc_date($data, 'deployment.completed_at');
    require_utc_date($data, 'created_at');
}

$command = $argv[1] ?? '';

if ($command === 'create') {
    $file = $argv[2] ?? '';

    if ($file === '') {
        fail('Usage : manifest.php create <fichier> [cle.pointee=valeur...]');
    }

    $data = [];

    foreach (array_slice($argv, 3) as $pair) {
        $parts = explode('=', $pair, 2);

        if (count($parts) !== 2) {
            fail("Entrée invalide, format attendu cle.pointee=valeur : {$pair}");
        }

        write_path($data, split_path($parts[0]), $parts[1]);
    }

    try {
        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    } catch (JsonException $exception) {
        fail('Manifeste impossible à sérialiser : '.$exception->getMessage());
    }

    if (file_put_contents($file, $json."\n") === false) {
        fail("Écriture impossible : {$file}");
    }

    exit(0);
}

if ($command === 'get') {
    $file = $argv[2] ?? '';
    $path = $argv[3] ?? '';

    if ($file === '' || $path === '') {
        fail('Usage : manifest.php get <fichier> <cle.pointee>');
    }

    $value = read_path(read_manifest($file), split_path($path));

    if (is_array($value)) {
        echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        exit(0);
    }

    echo (string) $value."\n";

    exit(0);
}

if ($command === 'validate') {
    $file = $argv[2] ?? '';

    if ($file === '') {
        fail('Usage : manifest.php validate <fichier>');
    }

    validate_manifest(read_manifest($file));

    exit(0);
}

fail('Usage : manifest.php <create|get|validate> ...');
