#!/usr/bin/env bash
#
# Publie le paquet de staging et son manifeste dans OVH Object Storage.
# Les objets sont créés par écriture conditionnelle If-None-Match: *.
#
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
project_root="$(cd "$script_dir/../../.." && pwd)"
manifest_tool="$project_root/.github/scripts/lib/manifest.php"

fail() {
  printf 'ERREUR: %s\n' "$*" >&2
  exit 1
}

usage() {
  cat <<'USAGE'
Usage :
  publish-ovh-artifact.sh \
    --tag <tag-rc> --commit <sha> --tree <sha> \
    --run-id <id> --run-attempt <n> \
    --artifact-id <id> --artifact-name <nom> \
    --deployment-completed-at <date-utc> \
    --package-dir <dossier> --manifest-dir <dossier>
USAGE
}

tag=""
commit_sha=""
tree_sha=""
run_id=""
run_attempt=""
artifact_id=""
artifact_name=""
deployment_completed_at=""
package_only=0
package_dir=""
manifest_dir=""

while (($#)); do
  case "$1" in
    --tag) tag="${2:-}"; shift 2 ;;
    --commit) commit_sha="${2:-}"; shift 2 ;;
    --tree) tree_sha="${2:-}"; shift 2 ;;
    --run-id) run_id="${2:-}"; shift 2 ;;
    --run-attempt) run_attempt="${2:-}"; shift 2 ;;
    --artifact-id) artifact_id="${2:-}"; shift 2 ;;
    --artifact-name) artifact_name="${2:-}"; shift 2 ;;
    --deployment-completed-at) deployment_completed_at="${2:-}"; shift 2 ;;
    --package-only) package_only=1; shift ;;
    --package-dir) package_dir="${2:-}"; shift 2 ;;
    --manifest-dir) manifest_dir="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) fail "Option inconnue : $1" ;;
  esac
done

[[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+-rc\.[1-9][0-9]*$ ]] || fail "Tag RC invalide."
[[ "$commit_sha" =~ ^[0-9a-f]{40}$ ]] || fail "Commit SHA invalide."
[[ "$tree_sha" =~ ^[0-9a-f]{40}$ ]] || fail "Tree SHA invalide."
[[ "$run_id" =~ ^[0-9]+$ ]] || fail "Run ID invalide."
[[ "$run_attempt" =~ ^[1-9][0-9]*$ ]] || fail "Run attempt invalide."
[[ "$artifact_id" =~ ^[0-9]+$ ]] || fail "Identifiant d'artefact GitHub invalide."
[[ "$artifact_name" == "chantier-package-$tag" ]] || fail "Nom d'artefact GitHub incohérent."
if (( package_only == 0 )); then
  [[ -n "$deployment_completed_at" ]] || fail "Date de fin du déploiement absente."
  [[ -n "$manifest_dir" ]] || fail "Dossier de manifeste absent."
fi
[[ -d "$package_dir" ]] || fail "Dossier de paquet introuvable."

for name in OVH_S3_ENDPOINT OVH_S3_BUCKET OVH_S3_REGION AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; do
  [[ -n "${!name:-}" ]] || fail "Configuration OVH/AWS absente : $name"
done

[[ "$OVH_S3_ENDPOINT" == "https://s3.eu-west-par.io.cloud.ovh.net" ]] || fail "Endpoint OVH inattendu."
[[ "$OVH_S3_BUCKET" == "c2me-chantier-deployments" ]] || fail "Bucket OVH inattendu."
[[ "$OVH_S3_REGION" == "eu-west-par" ]] || fail "Région OVH inattendue."
command -v aws >/dev/null 2>&1 || fail "AWS CLI absent du runner."
command -v php >/dev/null 2>&1 || fail "PHP absent du runner."

archive="$package_dir/chantier-$tag.tar.gz"
source_checksum="$archive.sha256"
[[ -f "$archive" && ! -L "$archive" ]] || fail "Archive source absente ou invalide : $archive"
[[ -f "$source_checksum" && ! -L "$source_checksum" ]] || fail "Checksum source absent ou invalide."

sha256="$(sha256sum "$archive" | awk '{print $1}')"
published_sha="$(awk 'NR == 1 {print $1}' "$source_checksum")"
[[ "$sha256" =~ ^[0-9a-f]{64}$ ]] || fail "SHA-256 local invalide."
[[ "$published_sha" == "$sha256" ]] || fail "Le checksum de build ne correspond pas au paquet."

size_bytes="$(wc -c < "$archive" | tr -d '[:space:]')"
[[ "$size_bytes" =~ ^[1-9][0-9]*$ ]] || fail "Taille du paquet invalide."

if (( package_only == 0 )); then mkdir -p "$manifest_dir"; fi
tmp_dir="$(mktemp -d)"
trap 'rm -rf "$tmp_dir"' EXIT

package_file="$tmp_dir/package.tar.gz"
checksum_file="$tmp_dir/package.tar.gz.sha256"
cp -- "$archive" "$package_file"
printf '%s  package.tar.gz\n' "$sha256" > "$checksum_file"

prefix="chantier/releases/$tag/$commit_sha/$run_id-$run_attempt"
package_key="$prefix/package.tar.gz"
checksum_key="$prefix/package.tar.gz.sha256"
manifest_key="$prefix/staging-manifest.json"

json_version_id() {
  php -r '
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $value = $data["VersionId"] ?? "";
    if (! is_string($value) || $value === "" || $value === "null") {
        fwrite(STDERR, "VersionId S3 absent : versioning du bucket requis.\\n");
        exit(1);
    }
    echo $value;
  '
}

put_new_object() {
  local key="$1"
  local file="$2"
  local content_type="$3"
  local response

  if ! response="$(aws s3api put-object \
    --endpoint-url "$OVH_S3_ENDPOINT" \
    --region "$OVH_S3_REGION" \
    --bucket "$OVH_S3_BUCKET" \
    --key "$key" \
    --body "$file" \
    --content-type "$content_type" \
    --if-none-match '*' \
    --no-cli-pager \
    --output json 2>"$tmp_dir/aws-put-error")"; then
    cat "$tmp_dir/aws-put-error" >&2
    fail "Publication conditionnelle refusée pour s3://$OVH_S3_BUCKET/$key (aucun écrasement n'est autorisé)."
  fi

  printf '%s' "$response" | json_version_id
}

get_exact_object() {
  local key="$1"
  local version_id="$2"
  local destination="$3"
  local response
  local returned_version

  response="$(aws s3api get-object \
    --endpoint-url "$OVH_S3_ENDPOINT" \
    --region "$OVH_S3_REGION" \
    --bucket "$OVH_S3_BUCKET" \
    --key "$key" \
    --version-id "$version_id" \
    --no-cli-pager \
    "$destination")" || fail "Impossible de relire la version S3 publiée : $key"

  returned_version="$(printf '%s' "$response" | json_version_id)" || fail "VersionId absent à la relecture : $key"
  [[ "$returned_version" == "$version_id" ]] || fail "VersionId différent à la relecture : $key"
}

package_version_id="$(put_new_object "$package_key" "$package_file" "application/gzip")"
checksum_version_id="$(put_new_object "$checksum_key" "$checksum_file" "text/plain")"

get_exact_object "$package_key" "$package_version_id" "$tmp_dir/package-downloaded.tar.gz"
downloaded_sha="$(sha256sum "$tmp_dir/package-downloaded.tar.gz" | awk '{print $1}')"
downloaded_size="$(wc -c < "$tmp_dir/package-downloaded.tar.gz" | tr -d '[:space:]')"
[[ "$downloaded_sha" == "$sha256" ]] || fail "SHA-256 de l'objet OVH différent du paquet construit."
[[ "$downloaded_size" == "$size_bytes" ]] || fail "Taille de l'objet OVH différente du paquet construit."

get_exact_object "$checksum_key" "$checksum_version_id" "$tmp_dir/checksum-downloaded.txt"
downloaded_checksum="$(awk 'NR == 1 {print $1}' "$tmp_dir/checksum-downloaded.txt")"
[[ "$downloaded_checksum" == "$sha256" ]] || fail "Checksum OVH incohérent avec le paquet."

if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
  {
    echo "package_key=$package_key"
    echo "package_version_id=$package_version_id"
    echo "checksum_key=$checksum_key"
    echo "checksum_version_id=$checksum_version_id"
    echo "sha256=$sha256"
    echo "size_bytes=$size_bytes"
  } >> "$GITHUB_OUTPUT"
fi

if (( package_only == 1 )); then
  printf 'Paquet staging publié et vérifié : s3://%s/%s (VersionId=%s, SHA-256=%s)\\n' \\
    "$OVH_S3_BUCKET" "$package_key" "$package_version_id" "$sha256"
  exit 0
fi

manifest_file="$manifest_dir/manifest.json"
php "$manifest_tool" create "$manifest_file" \
  schema_version=2 \
  environment=staging \
  version="$tag" \
  tag="$tag" \
  channel=rc \
  commit_sha="$commit_sha" \
  tree_sha="$tree_sha" \
  workflow.name=deploy-staging \
  workflow.run_id="$run_id" \
  workflow.run_attempt="$run_attempt" \
  package.version="$tag" \
  package.commit_sha="$commit_sha" \
  package.tree_sha="$tree_sha" \
  package.filename=package.tar.gz \
  package.sha256="$sha256" \
  package.size_bytes="$size_bytes" \
  package.checksum_filename=package.tar.gz.sha256 \
  package.workflow_run_id="$run_id" \
  package.workflow_run_attempt="$run_attempt" \
  storage.provider=ovh-s3 \
  storage.endpoint="$OVH_S3_ENDPOINT" \
  storage.bucket="$OVH_S3_BUCKET" \
  storage.region="$OVH_S3_REGION" \
  storage.package_key="$package_key" \
  storage.package_version_id="$package_version_id" \
  storage.checksum_key="$checksum_key" \
  storage.manifest_key="$manifest_key" \
  github_artifact.name="$artifact_name" \
  github_artifact.id="$artifact_id" \
  github_artifact.run_id="$run_id" \
  github_artifact.run_attempt="$run_attempt" \
  deployment.environment=staging \
  deployment.status=success \
  deployment.run_id="$run_id" \
  deployment.run_attempt="$run_attempt" \
  deployment.job=deploy \
  deployment.completed_at="$deployment_completed_at" \
  created_at="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"

php "$manifest_tool" validate "$manifest_file" >/dev/null

manifest_version_id="$(put_new_object "$manifest_key" "$manifest_file" "application/json")"
get_exact_object "$manifest_key" "$manifest_version_id" "$tmp_dir/manifest-downloaded.json"
cmp -s "$manifest_file" "$tmp_dir/manifest-downloaded.json" || fail "Le manifeste relu depuis OVH diffère du manifeste validé."

if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
  {
    echo "package_key=$package_key"
    echo "package_version_id=$package_version_id"
    echo "checksum_key=$checksum_key"
    echo "checksum_version_id=$checksum_version_id"
    echo "manifest_key=$manifest_key"
    echo "manifest_version_id=$manifest_version_id"
    echo "sha256=$sha256"
    echo "size_bytes=$size_bytes"
    echo "manifest_path=$manifest_file"
  } >> "$GITHUB_OUTPUT"
fi

printf 'Paquet publié et vérifié : s3://%s/%s (VersionId=%s, SHA-256=%s)\n' \
  "$OVH_S3_BUCKET" "$package_key" "$package_version_id" "$sha256"
printf 'Manifeste staging publié : s3://%s/%s (VersionId=%s)\n' \
  "$OVH_S3_BUCKET" "$manifest_key" "$manifest_version_id"
