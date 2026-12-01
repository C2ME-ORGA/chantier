#!/usr/bin/env bash
#
# Tests d'intégration isolés des scripts de publication OVH.
# Aucun accès réseau ni identifiant réel n'est utilisé.
set -euo pipefail

script_dir="$(cd "$(dirname "$BASH_SOURCE[0]")" && pwd)"
project_root="$(cd "$script_dir/../../.." && pwd)"
publisher="$script_dir/../deploy/publish-ovh-artifact.sh"
manifest_publisher="$script_dir/../deploy/publish-ovh-manifest.sh"
manifest_tool="$project_root/.github/scripts/lib/manifest.php"
work_dir="$(mktemp -d)"
fake_bin="$work_dir/bin"
storage="$work_dir/storage"
mkdir -p "$fake_bin" "$storage"
trap 'rm -rf "$work_dir"' EXIT

fail() {
  printf 'FAIL: %s\n' "$*" >&2
  exit 1
}

pass() {
  printf 'PASS: %s\n' "$*"
}

cat > "$fake_bin/aws" <<'FAKE_AWS'
#!/usr/bin/env bash
set -euo pipefail

[[ "$1" == s3api ]] || exit 90
operation="$2"
shift 2

bucket=""
key=""
body=""
version_id=""
destination=""
if_none_match=""

while (($#)); do
  case "$1" in
    --endpoint-url|--region|--content-type|--output) shift 2 ;;
    --bucket) bucket="$2"; shift 2 ;;
    --key) key="$2"; shift 2 ;;
    --body) body="$2"; shift 2 ;;
    --version-id) version_id="$2"; shift 2 ;;
    --if-none-match) if_none_match="$2"; shift 2 ;;
    --no-cli-pager) shift ;;
    *) destination="$1"; shift ;;
  esac
done

[[ "$bucket" == "c2me-chantier-deployments" && -n "$key" ]] || exit 91
object="$OVH_MOCK_STORAGE/$bucket/$key"
version_file="$object.version"

case "$operation" in
  put-object)
    [[ "$if_none_match" == "*" ]] || {
      echo "missing If-None-Match: *" >&2
      exit 92
    }
    [[ -f "$body" ]] || exit 93
    if [[ -e "$object" ]]; then
      echo "An error occurred (PreconditionFailed): object already exists" >&2
      exit 1
    fi
    mkdir -p "$(dirname "$object")"
    cp "$body" "$object"
    version="mock-$(printf '%s' "$key" | sha256sum | cut -c1-16)"
    printf '%s\n' "$version" > "$version_file"
    if [[ "${MOCK_OMIT_VERSION:-0}" == "1" ]]; then
      printf '{}\n'
    else
      printf '{"VersionId":"%s"}\n' "$version"
    fi
    ;;
  get-object)
    [[ -f "$object" && -f "$version_file" && -n "$destination" ]] || exit 94
    current_version="$(cat "$version_file")"
    if [[ -n "$version_id" && "$version_id" != "$current_version" ]]; then
      echo "NoSuchVersion" >&2
      exit 1
    fi
    mkdir -p "$(dirname "$destination")"
    cp "$object" "$destination"
    printf '{"VersionId":"%s"}\n' "$current_version"
    ;;
  *)
    echo "fake aws: operation inconnue $operation" >&2
    exit 95
    ;;
esac
FAKE_AWS
chmod +x "$fake_bin/aws"

export PATH="$fake_bin:$PATH"
export OVH_MOCK_STORAGE="$storage"
export OVH_S3_ENDPOINT="https://s3.eu-west-par.io.cloud.ovh.net"
export OVH_S3_BUCKET="c2me-chantier-deployments"
export OVH_S3_REGION="eu-west-par"
export AWS_ACCESS_KEY_ID="test-access-key"
export AWS_SECRET_ACCESS_KEY="test-secret-key"
export AWS_DEFAULT_REGION="eu-west-par"
export AWS_EC2_METADATA_DISABLED="true"

tag="v1.2.3-rc.1"
commit="0123456789abcdef0123456789abcdef01234567"
tree="abcdef0123456789abcdef0123456789abcdef01"
run_id="987654321"
run_attempt="1"
artifact_id="123456"
artifact_name="chantier-package-$tag"
completed_at="2026-12-01T10:00:00Z"

package_dir="$work_dir/package"
manifest_dir="$work_dir/manifest"
mkdir -p "$package_dir" "$manifest_dir"
printf 'contenu de test du paquet C2ME\n' > "$package_dir/chantier-$tag.tar.gz"
package_sha="$(sha256sum "$package_dir/chantier-$tag.tar.gz" | awk '{print $1}')"
printf '%s  chantier-%s.tar.gz\n' "$package_sha" "$tag" > "$package_dir/chantier-$tag.tar.gz.sha256"

publish_args=(
  --tag "$tag"
  --commit "$commit"
  --tree "$tree"
  --run-id "$run_id"
  --run-attempt "$run_attempt"
  --artifact-id "$artifact_id"
  --artifact-name "$artifact_name"
  --deployment-completed-at "$completed_at"
  --package-dir "$package_dir"
  --manifest-dir "$manifest_dir"
)

export GITHUB_OUTPUT="$work_dir/github-output"
: > "$GITHUB_OUTPUT"
bash "$publisher" "${publish_args[@]}" >/dev/null
php "$manifest_tool" validate "$manifest_dir/manifest.json" >/dev/null
grep -Fq "package_version_id=" "$GITHUB_OUTPUT" || fail "VersionId du paquet absent des outputs."
grep -Fq "manifest_version_id=" "$GITHUB_OUTPUT" || fail "VersionId du manifeste absent des outputs."
grep -Fq "package_key=chantier/releases/$tag/$commit/$run_id-$run_attempt/package.tar.gz" "$GITHUB_OUTPUT" || fail "Clé S3 canonique incorrecte."
pass "publication du paquet, checksum et manifeste avec VersionId"

stored_package="$storage/$OVH_S3_BUCKET/chantier/releases/$tag/$commit/$run_id-$run_attempt/package.tar.gz"
before_sha="$(sha256sum "$stored_package" | awk '{print $1}')"
if bash "$publisher" "${publish_args[@]}" >/dev/null 2>&1; then
  fail "une seconde publication a écrasé une clé S3 existante."
fi
after_sha="$(sha256sum "$stored_package" | awk '{print $1}')"
[[ "$before_sha" == "$after_sha" ]] || fail "l'objet existant a été modifié après le refus d'écrasement."
pass "refus atomique d'un second upload sur une clé existante"

bad_dir="$work_dir/bad-package"
mkdir -p "$bad_dir"
cp "$package_dir/chantier-$tag.tar.gz" "$bad_dir/"
printf '%s  chantier-%s.tar.gz\n' "$(printf '0%.0s' {1..64})" "$tag" > "$bad_dir/chantier-$tag.tar.gz.sha256"
if bash "$publisher" \
  --tag "$tag" --commit "$commit" --tree "$tree" \
  --run-id 987654322 --run-attempt 1 \
  --artifact-id "$artifact_id" --artifact-name "$artifact_name" \
  --deployment-completed-at "$completed_at" \
  --package-dir "$bad_dir" --manifest-dir "$work_dir/bad-manifest" >/dev/null 2>&1; then
  fail "un checksum source invalide a été accepté."
fi
pass "refus d'un checksum local incohérent"

# Le mode package-only publie et vérifie les objets sans créer de manifeste.
package_only_output="$work_dir/package-only-output"
export GITHUB_OUTPUT="$package_only_output"
: > "$GITHUB_OUTPUT"
bash "$publisher" \
  --tag "$tag" --commit "$commit" --tree "$tree" \
  --run-id 987654322 --run-attempt 1 \
  --artifact-id "$artifact_id" --artifact-name "$artifact_name" \
  --package-only --package-dir "$package_dir" > "$work_dir/package-only.log"
grep -Fq "package_version_id=" "$GITHUB_OUTPUT" || fail "VersionId du paquet absent en mode package-only."
grep -Fq "checksum_version_id=" "$GITHUB_OUTPUT" || fail "VersionId du checksum absent en mode package-only."
if grep -Fq "manifest_key=" "$GITHUB_OUTPUT"; then
  fail "Le mode package-only ne doit pas produire de référence de manifeste."
fi
package_only_key="chantier/releases/$tag/$commit/987654322-1/staging-manifest.json"
[[ ! -e "$storage/$OVH_S3_BUCKET/$package_only_key" ]] || fail "Le mode package-only a créé un manifeste."
pass "publication du paquet seul avant déploiement, sans manifeste anticipé"

# Le publisher générique accepte un manifeste staging canonique après succès du déploiement.
staging_manifest="$work_dir/staging-manifest.json"
package_size="$(wc -c < "$package_dir/chantier-$tag.tar.gz" | tr -d '[:space:]')"
package_only_version="$(awk -F= '$1 == "package_version_id" {print $2}' "$package_only_output")"
checksum_only_version="$(awk -F= '$1 == "checksum_version_id" {print $2}' "$package_only_output")"
package_only_key="chantier/releases/$tag/$commit/987654322-1/package.tar.gz"
checksum_only_key="$package_only_key.sha256"
php "$manifest_tool" create "$staging_manifest" \
  schema_version=2 environment=staging "version=$tag" "tag=$tag" channel=rc \
  "commit_sha=$commit" "tree_sha=$tree" \
  workflow.name=deploy-staging workflow.run_id=987654322 workflow.run_attempt=1 \
  "package.version=$tag" "package.commit_sha=$commit" "package.tree_sha=$tree" \
  package.filename=package.tar.gz "package.sha256=$package_sha" \
  "package.size_bytes=$package_size" package.checksum_filename=package.tar.gz.sha256 \
  package.workflow_run_id=987654322 package.workflow_run_attempt=1 \
  storage.provider=ovh-s3 "storage.endpoint=$OVH_S3_ENDPOINT" \
  "storage.bucket=$OVH_S3_BUCKET" "storage.region=$OVH_S3_REGION" \
  "storage.package_key=$package_only_key" "storage.package_version_id=$package_only_version" \
  "storage.checksum_key=$checksum_only_key" \
  "storage.manifest_key=chantier/releases/$tag/$commit/987654322-1/staging-manifest.json" \
  "github_artifact.name=$artifact_name" "github_artifact.id=$artifact_id" \
  github_artifact.run_id=987654322 github_artifact.run_attempt=1 \
  deployment.environment=staging deployment.status=success \
  deployment.run_id=987654322 deployment.run_attempt=1 deployment.job=deploy \
  deployment.completed_at="$completed_at" created_at="$completed_at"
php "$manifest_tool" validate "$staging_manifest" >/dev/null
export GITHUB_OUTPUT="$work_dir/staging-manifest-output"
bash "$manifest_publisher" "$staging_manifest" >/dev/null
grep -Fq "manifest_version_id=" "$GITHUB_OUTPUT" || fail "VersionId du manifeste staging absent."
pass "publication conditionnelle du manifeste staging après validation"
if bash "$manifest_publisher" "$staging_manifest" >/dev/null 2>&1; then
  fail "un manifeste staging existant a été écrasé."
fi
pass "refus d'écrasement du manifeste staging"

production_manifest="$work_dir/production-manifest.json"
package_key="chantier/releases/$tag/$commit/$run_id-$run_attempt/package.tar.gz"
checksum_key="chantier/releases/$tag/$commit/$run_id-$run_attempt/package.tar.gz.sha256"
staging_manifest_key="chantier/releases/$tag/$commit/$run_id-$run_attempt/staging-manifest.json"
package_version_id="$(php "$manifest_tool" get "$manifest_dir/manifest.json" storage.package_version_id)"
staging_manifest_version_id="$(awk -F= '$1 == "manifest_version_id" {print $2}' "$work_dir/github-output")"
package_size="$(wc -c < "$package_dir/chantier-$tag.tar.gz" | tr -d '[:space:]')"

php "$manifest_tool" create "$production_manifest" \
  schema_version=2 \
  environment=production \
  version=v1.2.3 \
  tag=v1.2.3 \
  channel=stable \
  commit_sha="$commit" \
  tree_sha="$tree" \
  workflow.name=deploy-production \
  workflow.run_id=999999 \
  workflow.run_attempt=1 \
  package.version="$tag" \
  package.commit_sha="$commit" \
  package.tree_sha="$tree" \
  package.filename=package.tar.gz \
  "package.sha256=$package_sha" \
  "package.size_bytes=$package_size" \
  package.checksum_filename=package.tar.gz.sha256 \
  "package.workflow_run_id=$run_id" \
  "package.workflow_run_attempt=$run_attempt" \
  storage.provider=ovh-s3 \
  "storage.endpoint=$OVH_S3_ENDPOINT" \
  "storage.bucket=$OVH_S3_BUCKET" \
  "storage.region=$OVH_S3_REGION" \
  "storage.package_key=$package_key" \
  "storage.package_version_id=$package_version_id" \
  "storage.checksum_key=$checksum_key" \
  storage.manifest_key=chantier/releases/v1.2.3/production/999999-1/production-manifest.json \
  "github_artifact.name=$artifact_name" \
  "github_artifact.id=$artifact_id" \
  "github_artifact.run_id=$run_id" \
  "github_artifact.run_attempt=$run_attempt" \
  deployment.environment=production \
  deployment.status=success \
  deployment.run_id=999999 \
  deployment.run_attempt=1 \
  deployment.job=deploy \
  deployment.completed_at=2026-12-01T11:00:00Z \
  "staging.candidate_tag=$tag" \
  "staging.commit_sha=$commit" \
  "staging.tree_sha=$tree" \
  "staging.run_id=$run_id" \
  "staging.run_attempt=$run_attempt" \
  "staging.manifest_key=$staging_manifest_key" \
  "staging.manifest_version_id=$staging_manifest_version_id" \
  "staging.package_key=$package_key" \
  "staging.package_version_id=$package_version_id" \
  "staging.package_sha256=$package_sha" \
  created_at=2026-12-01T11:00:00Z

php "$manifest_tool" validate "$production_manifest" >/dev/null
export GITHUB_OUTPUT="$work_dir/production-output"
bash "$manifest_publisher" "$production_manifest" >/dev/null
grep -Fq "manifest_version_id=" "$GITHUB_OUTPUT" || fail "VersionId du manifeste production absent."
pass "publication conditionnelle du manifeste production"

if bash "$manifest_publisher" "$production_manifest" >/dev/null 2>&1; then
  fail "un manifeste production existant a été écrasé."
fi
pass "refus d'écrasement du manifeste production"

printf 'Tests OVH publication : 5 scénarios réussis.\n'
