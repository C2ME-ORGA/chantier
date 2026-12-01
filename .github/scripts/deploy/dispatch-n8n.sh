#!/usr/bin/env bash
set -euo pipefail

fail() { printf 'ERREUR: %s\\n' "$*" >&2; exit 1; }
usage() {
  cat <<'USAGE'
Usage: dispatch-n8n.sh --payload <json-file>
Required environment:
  N8N_DEPLOYMENT_WEBHOOK_URL
  N8N_DEPLOYMENT_WEBHOOK_TOKEN
USAGE
}
payload_file=""
while (($#)); do
  case "$1" in
    --payload) payload_file="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) fail "Option inconnue : $1" ;;
  esac
done
[[ -n "$payload_file" && -f "$payload_file" && ! -L "$payload_file" ]] || fail "Fichier payload absent ou invalide."
: "${N8N_DEPLOYMENT_WEBHOOK_URL:?URL webhook absente}"
: "${N8N_DEPLOYMENT_WEBHOOK_TOKEN:?Token webhook absent}"
[[ "$N8N_DEPLOYMENT_WEBHOOK_URL" == https://* ]] || fail "Le webhook n8n doit utiliser HTTPS."
command -v php >/dev/null 2>&1 || fail "PHP absent."
command -v curl >/dev/null 2>&1 || fail "curl absent."

php -r '
$data = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$required = ["schema_version","event","correlation_id","environment","repository","tag","commit_sha","tree_sha","github_run_id","github_run_attempt","artifact_id","artifact_name","artifact"];
foreach ($required as $key) {
    if (!array_key_exists($key, $data)) { fwrite(STDERR, "Champ requis absent: {$key}\\n"); exit(1); }
}
if (($data["schema_version"] ?? null) !== 1 || ($data["event"] ?? null) !== "deployment.requested") exit(1);
if (($data["repository"] ?? null) !== "C2ME-ORGA/chantier") exit(1);
if (($data["environment"] ?? null) !== "staging") exit(1);
if (!is_string($data["tag"] ?? null) || !preg_match("/^v[0-9]+\\\\.[0-9]+\\\\.[0-9]+-rc\\\\.[1-9][0-9]*$/", $data["tag"])) exit(1);
if (!preg_match("/^[0-9]+$/", (string) ($data["artifact_id"] ?? ""))) exit(1);
if (!is_string($data["artifact_name"] ?? null) || $data["artifact_name"] !== "chantier-package-".$data["tag"]) exit(1);
if (!preg_match("/^[0-9a-f]{40}$/", $data["commit_sha"] ?? "")) exit(1);
if (!preg_match("/^[0-9a-f]{40}$/", $data["tree_sha"] ?? "")) exit(1);
if (!preg_match("/^[0-9]+$/", (string) ($data["github_run_id"] ?? ""))) exit(1);
if (!is_int($data["github_run_attempt"] ?? null) || $data["github_run_attempt"] < 1) exit(1);
$expectedCorrelation = sprintf("C2ME-ORGA/chantier:%s:%s:%d", $data["environment"], $data["github_run_id"], $data["github_run_attempt"]);
if (($data["correlation_id"] ?? null) !== $expectedCorrelation) exit(1);
$a = $data["artifact"];
if (!is_array($a) || ($a["bucket"] ?? null) !== "c2me-chantier-deployments") exit(1);
if (!preg_match("/^[0-9a-f]{64}$/", $a["sha256"] ?? "")) exit(1);
if (!is_int($a["size_bytes"] ?? null) || $a["size_bytes"] < 1) exit(1);
foreach (["package_key","package_version_id","checksum_key","checksum_version_id"] as $key) {
    if (!is_string($a[$key] ?? null) || $a[$key] === "" || $a[$key] === "null"
        || preg_match('/[\\x00-\\x1F\\x7F]/', $a[$key]) === 1) exit(1);
}
$prefix = sprintf("chantier/releases/%s/%s/%s-%s", $data["tag"], $data["commit_sha"], $data["github_run_id"], $data["github_run_attempt"]);
if (($a["package_key"] ?? null) !== $prefix."/package.tar.gz"
    || ($a["checksum_key"] ?? null) !== $prefix."/package.tar.gz.sha256") exit(1);
' "$payload_file" || fail "Payload de déploiement invalide."
expected_correlation="$(php -r '$d=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); echo $d["correlation_id"];' "$payload_file")"

response_file="$(mktemp)"
trap 'rm -f "$response_file"' EXIT
http_code="$(curl --proto '=https' --tlsv1.2 --silent --show-error --output "$response_file" --write-out '%{http_code}' \
  --max-time 20 --request POST \
  --header 'Content-Type: application/json' \
  --header "X-N8N-DEPLOYMENT-TOKEN: $N8N_DEPLOYMENT_WEBHOOK_TOKEN" \
  --data-binary "@$payload_file" \
  "$N8N_DEPLOYMENT_WEBHOOK_URL")" || fail "Appel du webhook n8n impossible."
[[ "$http_code" == "202" ]] || {
  printf 'Webhook n8n : HTTP %s\\n' "$http_code" >&2
  cat "$response_file" >&2
  exit 1
}
php -r '
$r = json_decode(file_get_contents($argv[1]), true);
if (!is_array($r) || !is_string($r["correlation_id"] ?? null) || $r["correlation_id"] !== $argv[2]) {
    fwrite(STDERR, "Réponse 202 sans correlation_id valide.\\n"); exit(1);
}
printf("Demande acceptée : %s\\n", $r["correlation_id"]);
' "$response_file" "$expected_correlation"
