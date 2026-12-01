#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

cat > "$tmp/callback.json" <<'JSON'
{"schema_version":1,"event":"n8n_deployment_completed","correlation_id":"C2ME-ORGA/chantier:staging:123456:1","environment":"staging","repository":"C2ME-ORGA/chantier","tag":"v1.2.0-rc.1","commit_sha":"0123456789abcdef0123456789abcdef01234567","tree_sha":"abcdef0123456789abcdef0123456789abcdef01","github_run_id":"123456","github_run_attempt":1,"status":"success","summary":"Deployment verified","artifact_id":"456789","artifact_name":"chantier-package-v1.2.0-rc.1","package_key":"chantier/releases/v1.2.0-rc.1/0123456789abcdef0123456789abcdef01234567/123456-1/package.tar.gz","package_version_id":"package-version-1","checksum_key":"chantier/releases/v1.2.0-rc.1/0123456789abcdef0123456789abcdef01234567/123456-1/package.tar.gz.sha256","checksum_version_id":"checksum-version-1","sha256":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","size_bytes":123456,"deployment_completed_at":"2026-12-01T10:00:00Z"}
JSON

validator="$root/.github/scripts/lib/validate-n8n-callback.php"
workflow="$root/.github/workflows/n8n-deployment-callback.yml"
dispatcher="$root/.github/scripts/deploy/dispatch-n8n.sh"
grep -q "Verify callback sender" "$workflow"
grep -q 'EXPECTED_APP_SLUG' "$workflow"
grep -q "Verify and publish staging manifest" "$workflow"
grep -q 'publish-ovh-manifest.sh' "$workflow"
grep -q 'aws s3api get-object' "$workflow"
grep -q 'environment: artifact-publish' "$workflow"
grep -q '\$expectedCorrelation = sprintf' "$dispatcher"
grep -q 'N8N_DEPLOYMENT_WEBHOOK_URL" == https://\*' "$dispatcher"
grep -q 'curl --proto '\''=https' "$dispatcher"
grep -q '\$r\["correlation_id"\] !== \$argv\[2\]' "$dispatcher"

# Le workflow staging doit publier uniquement le paquet avant le dispatch n8n.
staging_workflow="$root/.github/workflows/deploy-staging.yml"
grep -q '^  dispatch-n8n:' "$staging_workflow"
grep -q -- '--package-only' "$staging_workflow"
grep -q 'GH_TOKEN: ${{ github.token }}' "$staging_workflow"
grep -q 'N8N_DEPLOYMENT_WEBHOOK_URL' "$staging_workflow"
grep -q 'N8N_DEPLOYMENT_WEBHOOK_TOKEN' "$staging_workflow"
! grep -q 'SSH_PRIVATE_KEY' "$staging_workflow"
! grep -q 'remote-deploy.sh' "$staging_workflow"
grep -q 'checksum_version_id' "$dispatcher"
grep -q 'package.tar.gz.sha256' "$dispatcher"
grep -q 'source_status' "$workflow"

# Le dispatcher doit être syntaxiquement valide et évaluer réellement ses paramètres/secrets.
bash -n "$dispatcher"
grep -Fq 'payload_file="${2:-}"' "$dispatcher"
grep -Fq ': "${N8N_DEPLOYMENT_WEBHOOK_URL:?URL webhook absente}"' "$dispatcher"
grep -Fq ': "${N8N_DEPLOYMENT_WEBHOOK_TOKEN:?Token webhook absent}"' "$dispatcher"
if env -u N8N_DEPLOYMENT_WEBHOOK_URL -u N8N_DEPLOYMENT_WEBHOOK_TOKEN bash "$dispatcher" --payload "$tmp/callback.json" >"$tmp/dispatch.out" 2>"$tmp/dispatch.err"; then
  echo "Échec : dispatcher accepté un webhook sans configuration." >&2
  exit 1
fi
grep -q 'URL webhook absente' "$tmp/dispatch.err"

php "$validator" < "$tmp/callback.json" > "$tmp/validated.json"
php -r '$d=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); if(str_contains($d["summary"], "\\n") || str_contains($d["summary"], "\\r")) exit(1);' "$tmp/validated.json"

# Un callback d’échec staging ne dépend pas des références S3 du paquet.
php -r '$d=json_decode(file_get_contents($argv[1]),true); $d["status"]="failure"; foreach (["tree_sha","artifact_id","artifact_name","package_key","package_version_id","checksum_key","checksum_version_id","sha256","size_bytes","deployment_completed_at"] as $k) unset($d[$k]); echo json_encode($d);' "$tmp/callback.json" > "$tmp/staging-failure.json"
php "$validator" < "$tmp/staging-failure.json" >/dev/null

assert_rejected() {
  local name="$1"
  local expression="$2"
  php -r '$d=json_decode(file_get_contents($argv[1]),true); eval($argv[2]); echo json_encode($d);' "$tmp/callback.json" "$expression" "${3:-}" > "$tmp/invalid.json"
  if php "$validator" < "$tmp/invalid.json" >/dev/null 2>&1; then
    echo "Échec : callback invalide accepté ($name)." >&2
    exit 1
  fi
}

assert_rejected "statut" '$d["status"]="unknown";'
assert_rejected "corrélation" '$d["correlation_id"]="C2ME-ORGA/chantier:staging:999999:1";'
assert_rejected "tentative" '$d["github_run_attempt"]=0;'
assert_rejected "tag staging" '$d["tag"]="v1.2.0";'
assert_rejected "événement" '$d["event"]="deployment.requested";'
assert_rejected "clé paquet non canonique" '$d["package_key"]="chantier/other/package.tar.gz";'
assert_rejected "VersionId paquet absent" '$d["package_version_id"]="";'
assert_rejected "checksum invalide" '$d["sha256"]="invalid";'
assert_rejected "date calendaire impossible" '$d["deployment_completed_at"]="2026-02-30T10:00:00Z";'
assert_rejected "date mal formée" '$d["deployment_completed_at"]="2026-12-01 10:00:00";'
# Les métadonnées de succès refusent les retours à la ligne susceptibles d'injecter GITHUB_OUTPUT.
for field in tree_sha artifact_id artifact_name package_key package_version_id checksum_key checksum_version_id sha256 size_bytes deployment_completed_at; do
  assert_rejected "retour à la ligne dans $field" '$d[$argv[3]]="valid".chr(10)."INJECTED=value";' "$field"
done

# Les retours à la ligne du résumé sont neutralisés avant toute exposition en output.
php -r '$d=json_decode(file_get_contents($argv[1]),true); $d["summary"]="Deployment".chr(10)."EOF".chr(13).chr(10)."INJECTED=value"; echo json_encode($d);' "$tmp/callback.json" > "$tmp/summary-control.json"
php "$validator" < "$tmp/summary-control.json" > "$tmp/summary-normalized.json"
php -r '$d=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); if(strpos($d["summary"], chr(10)) !== false || strpos($d["summary"], chr(13)) !== false) exit(1);' "$tmp/summary-normalized.json"

php -r '$d=json_decode(file_get_contents($argv[1]),true); $d["environment"]="production"; $d["tag"]="v1.2.0"; $d["correlation_id"]="C2ME-ORGA/chantier:production:123456:1"; echo json_encode($d);' "$tmp/callback.json" > "$tmp/production.json"
php "$validator" < "$tmp/production.json" >/dev/null

echo "Contrat callback n8n : scénarios nominaux et rejets d’injection réussis."
