#!/usr/bin/env bash
#
# Publie un manifeste déjà validé dans OVH sans autoriser son remplacement.
#
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
project_root="$(cd "$script_dir/../../.." && pwd)"
manifest_tool="$project_root/.github/scripts/lib/manifest.php"

fail() {
  printf 'ERREUR: %s\n' "$*" >&2
  exit 1
}

manifest_file="${1:-}"
[[ -n "$manifest_file" && -f "$manifest_file" && ! -L "$manifest_file" ]] || fail "Fichier manifeste absent ou invalide."

for name in OVH_S3_ENDPOINT OVH_S3_BUCKET OVH_S3_REGION AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; do
  [[ -n "${!name:-}" ]] || fail "Configuration OVH/AWS absente : $name"
done

[[ "$OVH_S3_ENDPOINT" == "https://s3.eu-west-par.io.cloud.ovh.net" ]] || fail "Endpoint OVH inattendu."
[[ "$OVH_S3_BUCKET" == "c2me-chantier-deployments" ]] || fail "Bucket OVH inattendu."
[[ "$OVH_S3_REGION" == "eu-west-par" ]] || fail "Région OVH inattendue."
command -v aws >/dev/null 2>&1 || fail "AWS CLI absent du runner."
command -v php >/dev/null 2>&1 || fail "PHP absent du runner."

php "$manifest_tool" validate "$manifest_file" >/dev/null
environment="$(php "$manifest_tool" get "$manifest_file" environment)"
manifest_key="$(php "$manifest_tool" get "$manifest_file" storage.manifest_key)"

case "$environment" in
  staging)
    tag="$(php "$manifest_tool" get "$manifest_file" tag)"
    commit_sha="$(php "$manifest_tool" get "$manifest_file" commit_sha)"
    run_id="$(php "$manifest_tool" get "$manifest_file" workflow.run_id)"
    run_attempt="$(php "$manifest_tool" get "$manifest_file" workflow.run_attempt)"
    [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+-rc\.[1-9][0-9]*$ ]] || fail "Tag staging invalide."
    [[ "$commit_sha" =~ ^[0-9a-f]{40}$ ]] || fail "Commit staging invalide."
    [[ "$run_id" =~ ^[0-9]+$ && "$run_attempt" =~ ^[1-9][0-9]*$ ]] || fail "Run staging invalide."
    expected_key="chantier/releases/$tag/$commit_sha/$run_id-$run_attempt/staging-manifest.json"
    [[ "$manifest_key" == "$expected_key" ]] || fail "Clé de manifeste staging non canonique."
    ;;
  production)
    [[ "$manifest_key" == chantier/releases/*/production/*/production-manifest.json ]] || fail "Clé de manifeste production non canonique."
    ;;
  *)
    fail "Environnement de manifeste non pris en charge."
    ;;
esac

tmp_dir="$(mktemp -d)"
trap 'rm -rf "$tmp_dir"' EXIT

if ! response="$(aws s3api put-object \
  --endpoint-url "$OVH_S3_ENDPOINT" \
  --region "$OVH_S3_REGION" \
  --bucket "$OVH_S3_BUCKET" \
  --key "$manifest_key" \
  --body "$manifest_file" \
  --content-type application/json \
  --if-none-match '*' \
  --no-cli-pager \
  --output json 2>"$tmp_dir/aws-put-error")"; then
  cat "$tmp_dir/aws-put-error" >&2
  fail "Publication conditionnelle refusée pour s3://$OVH_S3_BUCKET/$manifest_key."
fi

version_id="$(printf '%s' "$response" | php -r '
  $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
  $value = $data["VersionId"] ?? "";
  if (! is_string($value) || $value === "" || $value === "null") {
      fwrite(STDERR, "VersionId S3 absent : versioning du bucket requis.\\n");
      exit(1);
  }
  echo $value;
')"

downloaded="$tmp_dir/manifest.json"
get_response="$(aws s3api get-object \
  --endpoint-url "$OVH_S3_ENDPOINT" \
  --region "$OVH_S3_REGION" \
  --bucket "$OVH_S3_BUCKET" \
  --key "$manifest_key" \
  --version-id "$version_id" \
  --no-cli-pager \
  "$downloaded")" || fail "Impossible de relire le manifeste $environment publié."

returned_version="$(printf '%s' "$get_response" | php -r '
  $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
  $value = $data["VersionId"] ?? "";
  if (! is_string($value) || $value === "" || $value === "null") {
      exit(1);
  }
  echo $value;
')" || fail "VersionId absent à la relecture du manifeste."

[[ "$returned_version" == "$version_id" ]] || fail "VersionId du manifeste différent après relecture."
cmp -s "$manifest_file" "$downloaded" || fail "Le manifeste relu depuis OVH diffère du manifeste validé."

if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
  {
    echo "manifest_key=$manifest_key"
    echo "manifest_version_id=$version_id"
  } >> "$GITHUB_OUTPUT"
fi

printf 'Manifeste production publié : s3://%s/%s (VersionId=%s)\n' "$environment" "$OVH_S3_BUCKET" "$manifest_key" "$version_id"
