#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

cat > "$tmp/callback.json" <<'JSON'
{"schema_version":1,"event":"n8n_deployment_completed","correlation_id":"C2ME-ORGA/chantier:staging:123456:1","environment":"staging","repository":"C2ME-ORGA/chantier","tag":"v1.2.0-rc.1","commit_sha":"0123456789abcdef0123456789abcdef01234567","github_run_id":"123456","github_run_attempt":1,"status":"success","summary":"Deployment verified"}
JSON

php "$root/.github/scripts/lib/validate-n8n-callback.php" < "$tmp/callback.json" >/dev/null
php -r '$d=json_decode(file_get_contents($argv[1]),true); $d["status"]="unknown"; echo json_encode($d);' "$tmp/callback.json" > "$tmp/invalid.json"
if php "$root/.github/scripts/lib/validate-n8n-callback.php" < "$tmp/invalid.json" >/dev/null 2>&1; then
  echo "Le callback invalide a été accepté." >&2
  exit 1
fi
echo "Contrat callback n8n : OK"
