#!/usr/bin/env bash
#
# Tests de l'automatisation de déploiement : validation des tags, des releases,
# de la promotion staging -> production, des scripts serveur et du paquet.
#
# Les fonctions des scripts serveur sont sourcées dynamiquement pour tester le
# nettoyage et les permissions ; les variables consommées par ces fonctions
# sont donc volontairement définies dans les sous-shells de test. SC2016
# (littéraux mono-quotés), SC2030 et SC2031 (exports locaux aux sous-shells)
# sont attendus dans ce fichier.
# shellcheck disable=SC1090,SC1091,SC2015,SC2016,SC2030,SC2031,SC2034,SC2154

set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
project_root="$(cd "$script_dir/../.." && pwd)"
workflows_dir="$project_root/.github/workflows"
work_dir="$(mktemp -d)"
fake_bin="$work_dir/bin"

passed=0
failed=0

cleanup() {
  rm -rf "$work_dir"
}
trap cleanup EXIT

pass() {
  passed=$((passed + 1))
}

fail() {
  failed=$((failed + 1))
  printf 'FAIL: %s\n' "$*" >&2
}

skip() {
  printf 'SKIP: %s\n' "$*" >&2
}

assert_contains() {
  local file="$1"
  local expected="$2"
  local label="$3"

  if grep -Fq -- "$expected" "$file"; then
    pass
  else
    fail "$label : '$file' ne contient pas '$expected'."
  fi
}

assert_not_contains() {
  local file="$1"
  local unexpected="$2"
  local label="$3"

  if grep -Fq -- "$unexpected" "$file"; then
    fail "$label : '$file' contient '$unexpected'."
  else
    pass
  fi
}

assert_file_lacks() {
  local file="$1"
  local unexpected="$2"
  local label="$3"

  if grep -Fq -- "$unexpected" "$file"; then
    fail "$label : '$file' contient '$unexpected'."
  else
    pass
  fi
}

repo_init() {
  local repo="$1"

  mkdir -p "$repo"
  (
    cd "$repo"
    git init --quiet
    git config user.name "Deployment Test"
    git config user.email "deployment-test@example.com"
    printf 'initial\n' > file.txt
    git add file.txt
    git commit --quiet -m "feat: initialiser le dépôt"
    git branch -M develop
  )
}

tag_annotated() {
  local repo="$1"
  local tag="$2"

  git -C "$repo" tag -a "$tag" -m "$tag"
}

tag_lightweight() {
  local repo="$1"
  local tag="$2"

  git -C "$repo" tag "$tag"
}

set_remote_ref() {
  local repo="$1"
  local ref="$2"
  local sha="$3"

  git -C "$repo" update-ref "refs/remotes/origin/${ref}" "$sha"
}

run_in_repo() {
  local repo="$1"
  shift

  (cd "$repo" && "$@")
}

run_fails() {
  local label="$1"
  shift

  if "$@" >/dev/null 2>&1; then
    fail "$label : la commande aurait dû échouer."
  else
    pass
  fi
}

run_fails_with_message() {
  local label="$1"
  local expected="$2"
  shift 2

  local log="$work_dir/last-failure.log"

  if "$@" >"$log" 2>&1; then
    fail "$label : la commande aurait dû échouer."
    return
  fi

  if grep -Fq -- "$expected" "$log"; then
    pass
  else
    fail "$label : message attendu '$expected' absent."
  fi
}

sha256_of() {
  sha256sum "$1" | awk '{print $1}'
}

fake_sha() {
  local char="$1"
  local output=""
  local index

  for index in $(seq 1 40); do
    output="${output}${char}"
  done

  printf '%s\n' "$output"
}

fake_sha256() {
  local char="$1"
  local output=""
  local index

  for index in $(seq 1 64); do
    output="${output}${char}"
  done

  printf '%s\n' "$output"
}

mkdir -p "$fake_bin"

# Certains environnements de développement (montages Windows) n'appliquent pas
# les modes POSIX. Les assertions de permissions sont alors ignorées, jamais
# contournées.
posix_modes_supported=0
mode_probe="$work_dir/mode-probe"
printf 'sonde\n' > "$mode_probe"

if chmod 640 "$mode_probe" 2>/dev/null && [[ "$(stat -c '%a' "$mode_probe" 2>/dev/null || true)" == '640' ]]; then
  posix_modes_supported=1
fi

# ---------------------------------------------------------------------------
# 1. Formats de version
# ---------------------------------------------------------------------------

# shellcheck source=../lib/versions.sh
source "$script_dir/lib/versions.sh"

if version_is_stable v1.4.0; then pass; else fail "v1.4.0 doit être une version stable."; fi
if version_is_stable v1.4.0-rc.1; then fail "v1.4.0-rc.1 ne doit pas être stable."; else pass; fi
if version_is_rc v1.4.0-rc.1; then pass; else fail "v1.4.0-rc.1 doit être une candidate."; fi
if version_is_rc v1.4.0-rc.0; then fail "rc.0 doit être refusé."; else pass; fi
if version_is_rc v01.4.0-rc.1; then fail "Un zéro initial doit être refusé."; else pass; fi
if [[ "$(version_base v1.4.0-rc.3)" == "v1.4.0" ]]; then pass; else fail "version_base est incorrect."; fi
if [[ "$(version_rc_number v1.4.0-rc.3)" == "3" ]]; then pass; else fail "version_rc_number est incorrect."; fi

# ---------------------------------------------------------------------------
# 2. Validation des tags
# ---------------------------------------------------------------------------

validate_tag="$script_dir/deploy/validate-tag.sh"

repo="$work_dir/tags"
repo_init "$repo"
tag_annotated "$repo" v0.2.0-rc.1
rc_commit="$(git -C "$repo" rev-parse HEAD)"
set_remote_ref "$repo" develop "$rc_commit"
set_remote_ref "$repo" main "$rc_commit"

output="$work_dir/tag-output"
run_in_repo "$repo" env GITHUB_OUTPUT="$output" bash "$validate_tag" \
  --channel staging --tag v0.2.0-rc.1 --ref origin/develop > "$output.stdout"

assert_contains "$output" "commit_sha=$rc_commit" "Tag RC sur develop"
assert_contains "$output" "tree_sha=$(git -C "$repo" rev-parse "v0.2.0-rc.1^{tree}")" "Tag RC sur develop"

tag_annotated "$repo" v0.2.0

run_fails "Tag stable refusé en staging" \
  run_in_repo "$repo" bash "$validate_tag" --channel staging --tag v0.2.0 --ref origin/develop

run_in_repo "$repo" bash "$validate_tag" --channel production --tag v0.2.0 --ref origin/main >/dev/null
pass

run_fails "Tag RC refusé en production" \
  run_in_repo "$repo" bash "$validate_tag" --channel production --tag v0.2.0-rc.1 --ref origin/main

(
  cd "$repo"
  printf 'nouveau\n' >> file.txt
  git add file.txt
  git commit --quiet -m "fix: avancer develop"
  git update-ref refs/remotes/origin/develop HEAD
)

# La branche a avancé après la création du tag : le tag reste valide tant que
# son commit appartient à l'historique de develop.
run_in_repo "$repo" bash "$validate_tag" --channel staging --tag v0.2.0-rc.1 --ref origin/develop > "$work_dir/tag-ancestor.out"
pass
assert_contains "$work_dir/tag-ancestor.out" "head_matches=false" "Tag ancêtre après avancée de develop"
assert_contains "$work_dir/tag-ancestor.out" "commit_sha=$(git -C "$repo" rev-parse 'v0.2.0-rc.1^{commit}')" "Tag ancêtre après avancée de develop"

repo="$work_dir/divergent-tag"
repo_init "$repo"
(
  cd "$repo"
  git switch --quiet -c side
  printf 'side\n' >> file.txt
  git add file.txt
  git commit --quiet -m "feat: branche divergente"
  git tag -a v0.4.0-rc.1 -m v0.4.0-rc.1
  git switch --quiet develop
  printf 'develop\n' >> file.txt
  git add file.txt
  git commit --quiet -m "fix: develop avance"
  git update-ref refs/remotes/origin/develop HEAD
)

run_fails "Tag hors de l'historique de develop refusé" \
  run_in_repo "$repo" bash "$validate_tag" --channel staging --tag v0.4.0-rc.1 --ref origin/develop

repo="$work_dir/lightweight"
repo_init "$repo"
tag_lightweight "$repo" v0.3.0-rc.1
set_remote_ref "$repo" develop "$(git -C "$repo" rev-parse HEAD)"

run_fails "Tag léger refusé" \
  run_in_repo "$repo" bash "$validate_tag" --channel staging --tag v0.3.0-rc.1 --ref origin/develop

run_fails "Format de tag invalide" \
  run_in_repo "$repo" bash "$validate_tag" --channel staging --tag v0.3.0-rc.0 --ref origin/develop

run_fails "Référence interdite" \
  run_in_repo "$repo" bash "$validate_tag" --channel staging --tag v0.3.0-rc.1 --ref origin/main

# ---------------------------------------------------------------------------
# 3. Validation des releases publiées
# ---------------------------------------------------------------------------

validate_release="$script_dir/deploy/validate-release.sh"
body="$work_dir/release-body.md"

write_body() {
  printf '%s\n' "$1" > "$body"
}

write_body '## Déploiement

Staging-Candidate: v0.2.0-rc.1'

run_in_repo "$repo" env GITHUB_OUTPUT="$work_dir/release-output" bash "$validate_release" \
  --tag v0.2.0 --draft false --prerelease false --body-file "$body" >/dev/null
pass

assert_contains "$work_dir/release-output" "candidate_tag=v0.2.0-rc.1" "Release avec candidate"

run_fails "Release brouillon refusée" \
  run_in_repo "$repo" bash "$validate_release" --tag v0.2.0 --draft true --prerelease false --body-file "$body"

run_fails "Prérelease refusée en production" \
  run_in_repo "$repo" bash "$validate_release" --tag v0.2.0 --draft false --prerelease true --body-file "$body"

run_fails "Tag RC refusé en production" \
  run_in_repo "$repo" bash "$validate_release" --tag v0.2.0-rc.1 --draft false --prerelease false --body-file "$body"

write_body 'Notes sans référence de candidate.'
run_fails "Release sans candidate staging refusée" \
  run_in_repo "$repo" bash "$validate_release" --tag v0.2.0 --draft false --prerelease false --body-file "$body"

write_body 'Staging-Candidate: v0.2.0-rc.1
Staging-Candidate: v0.2.0-rc.2'
run_fails "Release avec plusieurs candidates refusée" \
  run_in_repo "$repo" bash "$validate_release" --tag v0.2.0 --draft false --prerelease false --body-file "$body"

write_body 'Staging-Candidate: v0.3.0-rc.1'
run_fails "Candidate d'une autre version refusée" \
  run_in_repo "$repo" bash "$validate_release" --tag v0.2.0 --draft false --prerelease false --body-file "$body"

write_body 'Staging-Candidate: v0.2.0'
run_fails "Candidate non RC refusée" \
  run_in_repo "$repo" bash "$validate_release" --tag v0.2.0 --draft false --prerelease false --body-file "$body"

# ---------------------------------------------------------------------------
# 4. Manifestes JSON et schéma strict
# ---------------------------------------------------------------------------

manifest_tool="$script_dir/lib/manifest.php"
manifest_file="$work_dir/manifest.json"

create_staging_manifest() {
  local file="$1"
  local sha="${2:-$(fake_sha256 d)}"
  local version="${3:-v0.2.0-rc.1}"
  local status="${4:-success}"
  local commit tree

  commit="$(fake_sha a)"
  tree="$(fake_sha b)"

  php "$manifest_tool" create "$file" \
    schema_version=2 \
    environment=staging \
    version="$version" \
    tag="$version" \
    channel=rc \
    commit_sha="$commit" \
    tree_sha="$tree" \
    workflow.name=deploy-staging \
    workflow.run_id=123 \
    workflow.run_attempt=1 \
    package.version="$version" \
    package.commit_sha="$commit" \
    package.tree_sha="$tree" \
    package.filename=package.tar.gz \
    package.sha256="$sha" \
    package.size_bytes=2048 \
    package.checksum_filename=package.tar.gz.sha256 \
    package.workflow_run_id=123 \
    package.workflow_run_attempt=1 \
    storage.provider=ovh-s3 \
    storage.endpoint=https://s3.eu-west-par.io.cloud.ovh.net \
    storage.bucket=c2me-chantier-deployments \
    storage.region=eu-west-par \
    storage.package_key="chantier/releases/$version/$commit/123-1/package.tar.gz" \
    storage.package_version_id=ovh-package-version-123 \
    storage.checksum_key="chantier/releases/$version/$commit/123-1/package.tar.gz.sha256" \
    storage.manifest_key="chantier/releases/$version/$commit/123-1/staging-manifest.json" \
    github_artifact.name="chantier-package-$version" \
    github_artifact.id=456 \
    github_artifact.run_id=123 \
    github_artifact.run_attempt=1 \
    deployment.environment=staging \
    deployment.status="$status" \
    deployment.run_id=123 \
    deployment.run_attempt=1 \
    deployment.job=deploy \
    deployment.completed_at=2026-11-12T10:00:00Z \
    created_at=2026-11-12T10:00:00Z
}

create_production_manifest() {
  local file="$1"
  local commit tree package_key

  commit="$(fake_sha a)"
  tree="$(fake_sha b)"
  package_key="chantier/releases/v0.2.0-rc.1/$commit/123-1/package.tar.gz"

  php "$manifest_tool" create "$file" \
    schema_version=2 \
    environment=production \
    version=v0.2.0 \
    tag=v0.2.0 \
    channel=stable \
    commit_sha="$commit" \
    tree_sha="$tree" \
    workflow.name=deploy-production \
    workflow.run_id=999 \
    workflow.run_attempt=1 \
    package.version=v0.2.0-rc.1 \
    package.commit_sha="$commit" \
    package.tree_sha="$tree" \
    package.filename=package.tar.gz \
    package.sha256="$(fake_sha256 c)" \
    package.size_bytes=2048 \
    package.checksum_filename=package.tar.gz.sha256 \
    package.workflow_run_id=123 \
    package.workflow_run_attempt=1 \
    storage.provider=ovh-s3 \
    storage.endpoint=https://s3.eu-west-par.io.cloud.ovh.net \
    storage.bucket=c2me-chantier-deployments \
    storage.region=eu-west-par \
    storage.package_key="$package_key" \
    storage.package_version_id=ovh-package-version-123 \
    storage.checksum_key="chantier/releases/v0.2.0-rc.1/$commit/123-1/package.tar.gz.sha256" \
    storage.manifest_key=chantier/releases/v0.2.0/production/999-1/production-manifest.json \
    github_artifact.name=chantier-package-v0.2.0-rc.1 \
    github_artifact.id=456 \
    github_artifact.run_id=123 \
    github_artifact.run_attempt=1 \
    deployment.environment=production \
    deployment.status=success \
    deployment.run_id=999 \
    deployment.run_attempt=1 \
    deployment.job=deploy \
    deployment.completed_at=2026-11-12T10:00:00Z \
    staging.candidate_tag=v0.2.0-rc.1 \
    staging.commit_sha="$commit" \
    staging.tree_sha="$tree" \
    staging.run_id=123 \
    staging.run_attempt=1 \
    staging.manifest_key="chantier/releases/v0.2.0-rc.1/$commit/123-1/staging-manifest.json" \
    staging.manifest_version_id=ovh-manifest-version-123 \
    staging.package_key="$package_key" \
    staging.package_version_id=ovh-package-version-123 \
    staging.package_sha256="$(fake_sha256 c)" \
    created_at=2026-11-12T10:00:00Z
}

create_staging_manifest "$manifest_file"
php "$manifest_tool" validate "$manifest_file"
pass

if [[ "$(php "$manifest_tool" get "$manifest_file" workflow.run_id)" == "123" ]]; then pass; else fail "Lecture du manifeste incorrecte."; fi
if [[ "$(php "$manifest_tool" get "$manifest_file" github_artifact.id)" == "456" ]]; then pass; else fail "Lecture imbriquée du manifeste incorrecte."; fi
if [[ "$(php "$manifest_tool" get "$manifest_file" package.sha256)" == "$(fake_sha256 d)" ]]; then pass; else fail "Les valeurs du manifeste doivent être conservées."; fi

# Le schéma v2 est exclusif : les anciens manifestes et les anciens champs
# d'identité d'artefact GitHub ne peuvent pas être acceptés.
cp "$manifest_file" "$work_dir/manifest-v1.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["schema_version"]="1";file_put_contents($f,json_encode($d));' "$work_dir/manifest-v1.json"
run_fails_with_message "Manifeste v1 refusé" "Version de schéma non supportée" \
  php "$manifest_tool" validate "$work_dir/manifest-v1.json"

cp "$manifest_file" "$work_dir/manifest-legacy-artifact.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["artifact"]=["id"=>"456","name"=>"legacy"];file_put_contents($f,json_encode($d));' "$work_dir/manifest-legacy-artifact.json"
run_fails_with_message "Ancien champ artifact refusé" "Champ(s) non autorisé(s)" \
  php "$manifest_tool" validate "$work_dir/manifest-legacy-artifact.json"

cp "$manifest_file" "$work_dir/manifest-wrong-bucket.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["storage"]["bucket"]="another-bucket";file_put_contents($f,json_encode($d));' "$work_dir/manifest-wrong-bucket.json"
run_fails_with_message "Bucket OVH inattendu refusé" "Bucket OVH Object Storage inattendu" \
  php "$manifest_tool" validate "$work_dir/manifest-wrong-bucket.json"

cp "$manifest_file" "$work_dir/manifest-key-collision.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["storage"]["package_key"]="chantier/releases/v0.2.0-rc.1/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/999-1/package.tar.gz";file_put_contents($f,json_encode($d));' "$work_dir/manifest-key-collision.json"
run_fails_with_message "Clé S3 non canonique refusée" "Clé S3 du paquet non conforme" \
  php "$manifest_tool" validate "$work_dir/manifest-key-collision.json"

cp "$manifest_file" "$work_dir/manifest-no-version-id.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);unset($d["storage"]["package_version_id"]);file_put_contents($f,json_encode($d));' "$work_dir/manifest-no-version-id.json"
run_fails_with_message "Version S3 absente refusée" "Champ obligatoire absent" \
  php "$manifest_tool" validate "$work_dir/manifest-no-version-id.json"

cp "$manifest_file" "$work_dir/manifest-bad-checksum-key.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["storage"]["checksum_key"]="other/checksum";file_put_contents($f,json_encode($d));' "$work_dir/manifest-bad-checksum-key.json"
run_fails_with_message "Clé checksum incohérente refusée" "Clé S3 du checksum incohérente" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-checksum-key.json"

cp "$manifest_file" "$work_dir/manifest-zero-size.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["package"]["size_bytes"]="0";file_put_contents($f,json_encode($d));' "$work_dir/manifest-zero-size.json"
run_fails_with_message "Taille de paquet nulle refusée" "entier strictement positif" \
  php "$manifest_tool" validate "$work_dir/manifest-zero-size.json"

cp "$manifest_file" "$work_dir/manifest-deployment-pending.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["deployment"]["status"]="pending";file_put_contents($f,json_encode($d));' "$work_dir/manifest-deployment-pending.json"
run_fails_with_message "Déploiement non réussi refusé" "Valeur invalide pour deployment.status" \
  php "$manifest_tool" validate "$work_dir/manifest-deployment-pending.json"


run_fails "Clé de manifeste absente" \
  php "$manifest_tool" get "$manifest_file" artifact.absent

printf '{invalide' > "$work_dir/breaker.json"
run_fails "Manifeste JSON invalide refusé" \
  php "$manifest_tool" validate "$work_dir/breaker.json"

printf '{"status":"up"}' > "$work_dir/health.json"
run_fails "JSON non conforme au schéma refusé" \
  php "$manifest_tool" validate "$work_dir/health.json"

cp "$manifest_file" "$work_dir/manifest-missing.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);unset($d["github_artifact"]["id"]);file_put_contents($f,json_encode($d));' "$work_dir/manifest-missing.json"
run_fails_with_message "Champ obligatoire absent refusé" "Champ obligatoire absent" \
  php "$manifest_tool" validate "$work_dir/manifest-missing.json"

cp "$manifest_file" "$work_dir/manifest-empty.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["version"]="";file_put_contents($f,json_encode($d));' "$work_dir/manifest-empty.json"
run_fails_with_message "Champ obligatoire vide refusé" "Champ obligatoire vide" \
  php "$manifest_tool" validate "$work_dir/manifest-empty.json"

create_staging_manifest "$work_dir/manifest-bad-sha.json" "pas-un-sha"
run_fails_with_message "Empreinte SHA-256 invalide refusée" "Format invalide pour package.sha256" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-sha.json"

create_staging_manifest "$work_dir/manifest-bad-date.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["created_at"]="2026-13-40T99:99:99Z";file_put_contents($f,json_encode($d));' "$work_dir/manifest-bad-date.json"
run_fails_with_message "Date invalide refusée" "Date invalide pour created_at" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-date.json"

create_staging_manifest "$work_dir/manifest-bad-env.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["environment"]="preprod";file_put_contents($f,json_encode($d));' "$work_dir/manifest-bad-env.json"
run_fails_with_message "Environnement inconnu refusé" "Valeur invalide pour environment" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-env.json"

create_staging_manifest "$work_dir/manifest-bad-version.json" "$(fake_sha256 d)" "v0.2"
run_fails_with_message "Version SemVer invalide refusée" "Version de release candidate invalide" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-version.json"

create_staging_manifest "$work_dir/manifest-bad-run.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["workflow"]["run_id"]="abc";file_put_contents($f,json_encode($d));' "$work_dir/manifest-bad-run.json"
run_fails_with_message "Identifiant de run non numérique refusé" "identifiant numérique" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-run.json"

create_staging_manifest "$work_dir/manifest-bad-commit.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["commit_sha"]="abc";file_put_contents($f,json_encode($d));' "$work_dir/manifest-bad-commit.json"
run_fails_with_message "SHA Git invalide refusé" "Format invalide pour commit_sha" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-commit.json"

create_staging_manifest "$work_dir/manifest-bad-channel.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["channel"]="stable";file_put_contents($f,json_encode($d));' "$work_dir/manifest-bad-channel.json"
run_fails_with_message "Canal incohérent refusé" "Version stable invalide" \
  php "$manifest_tool" validate "$work_dir/manifest-bad-channel.json"

create_production_manifest "$work_dir/manifest-production.json"
php "$manifest_tool" validate "$work_dir/manifest-production.json"
pass

cp "$work_dir/manifest-production.json" "$work_dir/manifest-production-missing.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);unset($d["staging"]["candidate_tag"]);file_put_contents($f,json_encode($d));' "$work_dir/manifest-production-missing.json"
run_fails_with_message "Manifeste de production sans candidate refusé" "Champ obligatoire absent" \
  php "$manifest_tool" validate "$work_dir/manifest-production-missing.json"

cp "$work_dir/manifest-production.json" "$work_dir/manifest-production-mismatch.json"
php -r '$f=$argv[1];$d=json_decode(file_get_contents($f),true);$d["staging"]["candidate_tag"]="v0.3.0-rc.1";file_put_contents($f,json_encode($d));' "$work_dir/manifest-production-mismatch.json"
run_fails_with_message "Candidate incohérente refusée" "ne correspond pas à la version stable" \
  php "$manifest_tool" validate "$work_dir/manifest-production-mismatch.json"

# ---------------------------------------------------------------------------
# 5. Promotion staging -> production
# ---------------------------------------------------------------------------

resolve_promotion="$script_dir/deploy/resolve-promotion.sh"
gh_mock_dir="$work_dir/gh"
promotion_repo="$work_dir/promotion"
promotion_output="$work_dir/promotion-output"

write_fake_gh() {
  cat > "$fake_bin/gh" <<'FAKE_GH'
#!/usr/bin/env bash
set -euo pipefail

case "$1" in
  api)
    url="${2:-}"
    case "$url" in
      *"/actions/runs?"*)
        if [[ "$url" == *"page=2"* && -f "$GH_MOCK_DIR/runs-page2.json" ]]; then
          cat "$GH_MOCK_DIR/runs-page2.json"
        else
          cat "$GH_MOCK_DIR/runs.json"
        fi
        ;;
      *"/actions/runs/"*"/artifacts"*)
        if [[ "$url" == *"page=2"* && -f "$GH_MOCK_DIR/artifacts-page2.json" ]]; then
          cat "$GH_MOCK_DIR/artifacts-page2.json"
        else
          cat "$GH_MOCK_DIR/artifacts.json"
        fi
        ;;
      *) echo "fake gh: endpoint inattendu: $url" >&2; exit 1 ;;
    esac
    ;;
  run)
    name=""
    dir=""
    shift 2
    shift
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --name) name="$2"; shift 2 ;;
        --dir) dir="$2"; shift 2 ;;
        --repo) shift 2 ;;
        *) shift ;;
      esac
    done
    mkdir -p "$dir"
    if [[ "$name" == chantier-package-* ]]; then
      cp -R "$GH_MOCK_DIR/package/." "$dir/"
    elif [[ "$name" == chantier-manifest-* ]]; then
      cp -R "$GH_MOCK_DIR/manifest/." "$dir/"
    else
      echo "fake gh: artefact inconnu: $name" >&2
      exit 1
    fi
    ;;
  *)
    echo "fake gh: commande inattendue: $1" >&2
    exit 1
    ;;
esac
FAKE_GH
  chmod +x "$fake_bin/gh"
}

write_fake_aws() {
  cat > "$fake_bin/aws" <<'FAKE_AWS'
#!/usr/bin/env bash
set -euo pipefail

[[ "$1" == "s3api" && "$2" == "get-object" ]] || {
  echo "fake aws: commande inattendue" >&2
  exit 1
}

key=""
version_id=""
destination=""
shift 2
while (($#)); do
  case "$1" in
    --endpoint-url|--region|--bucket|--output) shift 2 ;;
    --key) key="$2"; shift 2 ;;
    --version-id) version_id="$2"; shift 2 ;;
    --no-cli-pager) shift ;;
    *) destination="$1"; shift ;;
  esac
done

case "$key" in
  */package.tar.gz)
    source="$GH_MOCK_DIR/s3/package.tar.gz"
    expected_version="ovh-package-version-123"
    ;;
  */package.tar.gz.sha256)
    source="$GH_MOCK_DIR/s3/package.tar.gz.sha256"
    expected_version="ovh-checksum-version-123"
    ;;
  */staging-manifest.json)
    source="$GH_MOCK_DIR/s3/staging-manifest.json"
    expected_version="ovh-manifest-version-123"
    ;;
  *)
    echo "fake aws: clé inattendue: $key" >&2
    exit 1
    ;;
esac

[[ -f "$source" && -n "$destination" ]] || {
  echo "fake aws: objet ou destination absent" >&2
  exit 1
}
if [[ -n "$version_id" && "$version_id" != "$expected_version" ]]; then
  echo "fake aws: VersionId inattendu" >&2
  exit 1
fi

mkdir -p "$(dirname "$destination")"
cp "$source" "$destination"
printf '{"VersionId":"%s"}\n' "$expected_version"
FAKE_AWS
  chmod +x "$fake_bin/aws"
}

write_fake_gh
write_fake_aws

init_promotion_repo() {
  local repo="$1"
  local mode="${2:-same-tree}"

  repo_init "$repo"
  (
    cd "$repo"
    printf 'base\n' > file.txt
    git add file.txt
    git commit --quiet -m "feat: base"
    git tag -a v0.2.0-rc.1 -m v0.2.0-rc.1
    git update-ref refs/remotes/origin/develop HEAD
    git switch --quiet -c main

    if [[ "$mode" == "mutate-tree" ]]; then
      printf 'changement\n' >> file.txt
      git add file.txt
      git commit --quiet -m "fix: changement divergent"
    else
      git commit --quiet --allow-empty -m "chore: fusion develop dans main"
    fi

    git tag -a v0.2.0 -m v0.2.0
    git update-ref refs/remotes/origin/main HEAD
  )
}

write_runs() {
  local file="$1"
  local head_sha="$2"
  local conclusion="$3"

  cat > "$file" <<JSON
{"total_count":1,"workflow_runs":[{"id":123,"run_attempt":1,"status":"completed","conclusion":"${conclusion}","head_sha":"${head_sha}","event":"push","head_branch":"v0.2.0-rc.1","path":".github/workflows/deploy-staging.yml","created_at":"2026-11-12T10:00:00Z"}]}
JSON
}

write_artifacts() {
  local file="$1"
  local package_expired="$2"
  local manifest_expired="$3"

  cat > "$file" <<JSON
{"total_count":2,"artifacts":[{"id":456,"expired":${package_expired},"name":"chantier-package-v0.2.0-rc.1","size_in_bytes":2048},{"id":457,"expired":${manifest_expired},"name":"chantier-manifest-v0.2.0-rc.1","size_in_bytes":512}]}
JSON
}

write_manifest_fixture() {
  local file="$1"
  local sha="$2"
  local status="${3:-success}"
  local commit tree

  commit="$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')"
  tree="$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{tree}')"

  php "$manifest_tool" create "$file" \
    schema_version=2 \
    environment=staging \
    version=v0.2.0-rc.1 \
    tag=v0.2.0-rc.1 \
    channel=rc \
    commit_sha="$commit" \
    tree_sha="$tree" \
    workflow.name=deploy-staging \
    workflow.run_id=123 \
    workflow.run_attempt=1 \
    package.version=v0.2.0-rc.1 \
    package.commit_sha="$commit" \
    package.tree_sha="$tree" \
    package.filename=package.tar.gz \
    package.sha256="$sha" \
    "package.size_bytes=$package_size" \
    package.checksum_filename=package.tar.gz.sha256 \
    package.workflow_run_id=123 \
    package.workflow_run_attempt=1 \
    storage.provider=ovh-s3 \
    storage.endpoint=https://s3.eu-west-par.io.cloud.ovh.net \
    storage.bucket=c2me-chantier-deployments \
    storage.region=eu-west-par \
    storage.package_key="chantier/releases/v0.2.0-rc.1/$commit/123-1/package.tar.gz" \
    storage.package_version_id=ovh-package-version-123 \
    storage.checksum_key="chantier/releases/v0.2.0-rc.1/$commit/123-1/package.tar.gz.sha256" \
    storage.manifest_key="chantier/releases/v0.2.0-rc.1/$commit/123-1/staging-manifest.json" \
    github_artifact.name=chantier-package-v0.2.0-rc.1 \
    github_artifact.id=456 \
    github_artifact.run_id=123 \
    github_artifact.run_attempt=1 \
    deployment.environment=staging \
    deployment.status="$status" \
    deployment.run_id=123 \
    deployment.run_attempt=1 \
    deployment.job=deploy \
    deployment.completed_at=2026-11-12T10:00:00Z \
    created_at=2026-11-12T10:00:00Z
}

run_promotion() {
  (
    cd "$promotion_repo"
    export PATH="$fake_bin:$PATH"
    hash -r
    [[ "$(command -v gh)" == "$fake_bin/gh" ]] || { echo "Mock gh introuvable dans PATH." >&2; exit 1; }
    [[ "$(command -v aws)" == "$fake_bin/aws" ]] || { echo "Mock aws introuvable dans PATH." >&2; exit 1; }
    export GH_MOCK_DIR="$gh_mock_dir"
    export RELEASE_TAG=v0.2.0
    export CANDIDATE_TAG=v0.2.0-rc.1
    export GITHUB_REPOSITORY=C2ME-ORGA/chantier
    export WORK_DIR="$work_dir/promo-work"
    export GITHUB_OUTPUT="$promotion_output"
    export OVH_S3_ENDPOINT=https://s3.eu-west-par.io.cloud.ovh.net
    export OVH_S3_BUCKET=c2me-chantier-deployments
    export OVH_S3_REGION=eu-west-par
    export AWS_ACCESS_KEY_ID=test-access-key
    export AWS_SECRET_ACCESS_KEY=test-secret-key
    bash "$resolve_promotion"
  )
}

prepare_promotion_case() {
  local mode="${1:-same-tree}"

  rm -rf "$promotion_repo" "$gh_mock_dir" "$promotion_output" "$work_dir/promo-work"
  init_promotion_repo "$promotion_repo" "$mode"

  mkdir -p "$gh_mock_dir/package" "$gh_mock_dir/manifest"

  printf 'paquet\n' > "$gh_mock_dir/payload.txt"
  tar -czf "$gh_mock_dir/package/chantier-v0.2.0-rc.1.tar.gz" -C "$gh_mock_dir" payload.txt
  package_sha="$(sha256_of "$gh_mock_dir/package/chantier-v0.2.0-rc.1.tar.gz")"
  package_size="$(wc -c < "$gh_mock_dir/package/chantier-v0.2.0-rc.1.tar.gz" | tr -d '[:space:]')"

  printf '%s  chantier-v0.2.0-rc.1.tar.gz\n' "$package_sha" \
    > "$gh_mock_dir/package/chantier-v0.2.0-rc.1.tar.gz.sha256"

  write_manifest_fixture "$gh_mock_dir/manifest/manifest.json" "$package_sha"
  mkdir -p "$gh_mock_dir/s3"
  cp "$gh_mock_dir/package/chantier-v0.2.0-rc.1.tar.gz" "$gh_mock_dir/s3/package.tar.gz"
  printf '%s  package.tar.gz\n' "$package_sha" > "$gh_mock_dir/s3/package.tar.gz.sha256"
  cp "$gh_mock_dir/manifest/manifest.json" "$gh_mock_dir/s3/staging-manifest.json"
  write_runs "$gh_mock_dir/runs.json" "$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')" success
  write_artifacts "$gh_mock_dir/artifacts.json" false false
}

# 5.1 Promotion nominale.
prepare_promotion_case
: > "$promotion_output"

if run_promotion > "$work_dir/promotion.stdout" 2> "$work_dir/promotion.stderr"; then
  pass
  assert_contains "$promotion_output" "candidate_tag=v0.2.0-rc.1" "Promotion nominale"
  assert_contains "$promotion_output" "staging_run_id=123" "Promotion nominale"
  assert_contains "$promotion_output" "staging_run_attempt=1" "Promotion nominale"
  assert_contains "$promotion_output" "staging_manifest_version_id=ovh-manifest-version-123" "Promotion nominale"
  assert_contains "$promotion_output" "package_size_bytes=$package_size" "Promotion nominale"
  assert_contains "$promotion_output" "package_artifact_id=456" "Promotion nominale"
  assert_contains "$promotion_output" "sha256=$package_sha" "Promotion nominale"
else
  cat "$work_dir/promotion.stderr" >&2
  fail "Promotion nominale : la résolution aurait dû réussir."
fi

# 5.2 Arbres Git différents.
prepare_promotion_case mutate-tree
run_fails "Arbres Git différents refusés" run_promotion

# 5.3 Artefact de paquet expiré.
prepare_promotion_case
write_artifacts "$gh_mock_dir/artifacts.json" true false
run_fails "Artefact expiré refusé" run_promotion

# 5.4 Manifeste manquant.
prepare_promotion_case
cat > "$gh_mock_dir/artifacts.json" <<'JSON'
{"total_count":1,"artifacts":[{"id":456,"expired":false,"name":"chantier-package-v0.2.0-rc.1","size_in_bytes":2048}]}
JSON
run_fails "Artefact de manifeste manquant refusé" run_promotion

# 5.5 Empreinte incorrecte.
prepare_promotion_case
printf 'contenu altéré\n' >> "$gh_mock_dir/package/chantier-v0.2.0-rc.1.tar.gz"
run_fails "Empreinte SHA-256 incorrecte refusée" run_promotion

# 5.5bis L'objet OVH doit être strictement identique à l'artefact temporaire GitHub.
prepare_promotion_case
printf 'altération OVH\n' >> "$gh_mock_dir/s3/package.tar.gz"
run_fails_with_message "Paquet OVH altéré refusé" "ne correspond pas au paquet GitHub temporaire" run_promotion

# 5.5ter Le manifeste OVH doit être identique au manifeste v2 validé.
prepare_promotion_case
printf '\n' >> "$gh_mock_dir/s3/staging-manifest.json"
run_fails_with_message "Manifeste OVH divergent refusé" "diffère du manifeste validé" run_promotion

# 5.6 Provenance incohérente.
prepare_promotion_case
write_runs "$gh_mock_dir/runs.json" "$(fake_sha b)" success
run_fails "Provenance incohérente refusée" run_promotion

# 5.7 Déploiement staging en échec.
prepare_promotion_case
write_runs "$gh_mock_dir/runs.json" "$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')" failure
run_fails "Exécution de staging en échec refusée" run_promotion

# 5.8 Tag de candidate non annoté.
prepare_promotion_case
git -C "$promotion_repo" tag -d v0.2.0-rc.1 >/dev/null
git -C "$promotion_repo" tag v0.2.0-rc.1 "$(git -C "$promotion_repo" rev-parse 'v0.2.0^{commit}')"
run_fails "Tag de candidate non annoté refusé" run_promotion

# 5.9 Statut de déploiement staging incohérent.
prepare_promotion_case
write_manifest_fixture "$gh_mock_dir/manifest/manifest.json" \
  "$(sha256_of "$gh_mock_dir/package/chantier-v0.2.0-rc.1.tar.gz")" failure
run_fails "Statut de staging incohérent refusé" run_promotion

# 5.10 Exécution de staging non terminée.
prepare_promotion_case
cat > "$gh_mock_dir/runs.json" <<JSON
{"total_count":1,"workflow_runs":[{"id":123,"run_attempt":1,"status":"in_progress","conclusion":null,"head_sha":"$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')","event":"push","head_branch":"v0.2.0-rc.1","path":".github/workflows/deploy-staging.yml","created_at":"2026-11-12T10:00:00Z"}]}
JSON
run_fails "Exécution de staging non terminée refusée" run_promotion

# 5.11 Pagination des exécutions : la correspondance est en page 2.
prepare_promotion_case
rc_commit="$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')"
entries=""

for index in $(seq 1 100); do
  entries+="{\"id\":$((1000 + index)),\"status\":\"completed\",\"conclusion\":\"success\",\"head_sha\":\"$(fake_sha e)\",\"head_branch\":\"other-${index}\",\"event\":\"push\",\"path\":\".github/workflows/deploy-staging.yml\",\"created_at\":\"2026-11-12T09:00:00Z\"},"
done

printf '{"total_count":101,"workflow_runs":[%s]}\n' "${entries%,}" > "$gh_mock_dir/runs.json"
write_runs "$gh_mock_dir/runs-page2.json" "$rc_commit" success

if run_promotion >/dev/null 2>&1; then pass; else fail "Pagination des exécutions : la résolution aurait dû réussir."; fi

# 5.12 Pagination des artefacts.
prepare_promotion_case
entries=""

for index in $(seq 1 100); do
  entries+="{\"id\":$((2000 + index)),\"expired\":false,\"name\":\"other-${index}\",\"size_in_bytes\":1},"
done

printf '{"total_count":102,"artifacts":[%s]}\n' "${entries%,}" > "$gh_mock_dir/artifacts.json"
cat > "$gh_mock_dir/artifacts-page2.json" <<'JSON'
{"total_count":2,"artifacts":[{"id":456,"expired":false,"name":"chantier-package-v0.2.0-rc.1","size_in_bytes":2048},{"id":457,"expired":false,"name":"chantier-manifest-v0.2.0-rc.1","size_in_bytes":512}]}
JSON

if run_promotion >/dev/null 2>&1; then pass; else fail "Pagination des artefacts : la résolution aurait dû réussir."; fi

# 5.13 Plusieurs artefacts portant le même nom.
prepare_promotion_case
cat > "$gh_mock_dir/artifacts.json" <<'JSON'
{"total_count":3,"artifacts":[{"id":456,"expired":false,"name":"chantier-package-v0.2.0-rc.1","size_in_bytes":2048},{"id":458,"expired":false,"name":"chantier-package-v0.2.0-rc.1","size_in_bytes":2048},{"id":457,"expired":false,"name":"chantier-manifest-v0.2.0-rc.1","size_in_bytes":512}]}
JSON
run_fails_with_message "Artefact ambigu refusé" "ambiguïté" run_promotion

# 5.14 Événement de déclenchement inattendu.
prepare_promotion_case
rc_commit="$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')"
cat > "$gh_mock_dir/runs.json" <<JSON
{"total_count":1,"workflow_runs":[{"id":123,"run_attempt":1,"status":"completed","conclusion":"success","head_sha":"$rc_commit","head_branch":"v0.2.0-rc.1","event":"workflow_dispatch","path":".github/workflows/deploy-staging.yml","created_at":"2026-11-12T10:00:00Z"}]}
JSON
run_fails_with_message "Événement inattendu refusé" "déclenchée par un push" run_promotion

# 5.15 Workflow inattendu.
prepare_promotion_case
rc_commit="$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')"
cat > "$gh_mock_dir/runs.json" <<JSON
{"total_count":1,"workflow_runs":[{"id":123,"run_attempt":1,"status":"completed","conclusion":"success","head_sha":"$rc_commit","head_branch":"v0.2.0-rc.1","event":"push","path":".github/workflows/other.yml","created_at":"2026-11-12T10:00:00Z"}]}
JSON
run_fails_with_message "Workflow inattendu refusé" "workflow inattendu" run_promotion

# 5.16 Exécution sur un autre tag.
prepare_promotion_case
rc_commit="$(git -C "$promotion_repo" rev-parse 'v0.2.0-rc.1^{commit}')"
cat > "$gh_mock_dir/runs.json" <<JSON
{"total_count":1,"workflow_runs":[{"id":123,"run_attempt":1,"status":"completed","conclusion":"success","head_sha":"$rc_commit","head_branch":"v0.2.0-rc.2","event":"push","path":".github/workflows/deploy-staging.yml","created_at":"2026-11-12T10:00:00Z"}]}
JSON
run_fails_with_message "Exécution d'un autre tag refusée" "aucune exécution" run_promotion

# ---------------------------------------------------------------------------
# 6. Script serveur : validation et dry-run
# ---------------------------------------------------------------------------

remote_deploy="$script_dir/deploy/remote-deploy.sh"
remote_check="$script_dir/deploy/remote-check.sh"

build_deploy_package() {
  local dir="$1"
  local include_env="${2:-no}"
  local payload="$dir/payload"

  rm -rf "$dir"
  mkdir -p "$payload/vendor" "$payload/public"

  printf '<?php\n' > "$payload/artisan"
  printf '<?php\n' > "$payload/vendor/autoload.php"
  printf '<?php\n' > "$payload/public/index.php"

  if [[ "$include_env" == "yes" ]]; then
    printf 'APP_ENV=staging\n' > "$payload/.env"
  fi

  tar -czf "$dir/package.tar.gz" -C "$payload" .

  rm -rf "$payload"
  sha256_of "$dir/package.tar.gz"
}

deploy_sha="$(build_deploy_package "$work_dir/deploy-pkg")"
deploy_commit="$(fake_sha a)"
deploy_tree="$(fake_sha b)"

run_deploy() {
  local environment="$1"
  local expected_path="$2"
  local sha="$3"
  local package="$4"

  bash "$remote_deploy" \
    --environment "$environment" \
    --release-id "v0.2.0-rc.1-123-1" \
    --version v0.2.0-rc.1 \
    --commit "$deploy_commit" \
    --tree "$deploy_tree" \
    --artifact-id 456 \
    --sha256 "$sha" \
    --package "$package" \
    --expected-path "$expected_path" \
    --route-cache true \
    --queue-restart false \
    --dry-run >/dev/null
}

run_deploy staging /www/wwwroot/chantier-staging.c2me.ovh "$deploy_sha" "$work_dir/deploy-pkg/package.tar.gz"
pass

run_fails "Environnement incorrect refusé" \
  bash "$remote_deploy" --environment testing --release-id "v0.2.0-rc.1-1-1" \
    --version v0.2.0-rc.1 --commit "$deploy_commit" --tree "$deploy_tree" \
    --artifact-id 456 --sha256 "$deploy_sha" --package "$work_dir/deploy-pkg/package.tar.gz" \
    --expected-path /www/wwwroot/chantier-staging.c2me.ovh --dry-run

run_fails "Chemin de production refusé en staging" \
  run_deploy staging /www/wwwroot/chantier.c2me.fr "$deploy_sha" "$work_dir/deploy-pkg/package.tar.gz"

run_fails "Chemin de staging refusé en production" \
  run_deploy production /www/wwwroot/chantier-staging.c2me.ovh "$deploy_sha" "$work_dir/deploy-pkg/package.tar.gz"

run_fails "Empreinte incorrecte refusée" \
  run_deploy staging /www/wwwroot/chantier-staging.c2me.ovh "$(fake_sha256 c)" "$work_dir/deploy-pkg/package.tar.gz"

run_fails "Identifiant de release interdit refusé" \
  bash "$remote_deploy" --environment staging --release-id "../production" \
    --version v0.2.0-rc.1 --commit "$deploy_commit" --tree "$deploy_tree" \
    --artifact-id 456 --sha256 "$deploy_sha" --package "$work_dir/deploy-pkg/package.tar.gz" \
    --expected-path /www/wwwroot/chantier-staging.c2me.ovh --dry-run

env_sha="$(build_deploy_package "$work_dir/deploy-env" yes)"
run_fails "Paquet contenant un .env refusé" \
  run_deploy staging /www/wwwroot/chantier-staging.c2me.ovh "$env_sha" "$work_dir/deploy-env/package.tar.gz"

run_fails "Contrôle post-déploiement avec chemin interdit" \
  bash "$remote_check" --environment staging --release-id "v0.2.0-rc.1-123-1" \
    --version v0.2.0-rc.1 --commit "$deploy_commit" --sha256 "$deploy_sha" \
    --expected-path /www/wwwroot/chantier.c2me.fr --dry-run

bash "$remote_check" --environment production --release-id "v0.2.0-123-1" \
  --version v0.2.0 --commit "$deploy_commit" --sha256 "$deploy_sha" \
  --expected-path /www/wwwroot/chantier.c2me.fr --dry-run >/dev/null
pass

# 6.0 Chemins aaPanel validés et refus des anciens chemins.
assert_contains "$remote_deploy" "readonly STAGING_ROOT='/www/wwwroot/chantier-staging.c2me.ovh'" "Chemin staging exact"
assert_contains "$remote_deploy" "readonly PRODUCTION_ROOT='/www/wwwroot/chantier.c2me.fr'" "Chemin production exact"
assert_contains "$remote_check" "readonly STAGING_ROOT='/www/wwwroot/chantier-staging.c2me.ovh'" "Chemin staging exact (contrôle)"
assert_contains "$remote_check" "readonly PRODUCTION_ROOT='/www/wwwroot/chantier.c2me.fr'" "Chemin production exact (contrôle)"
assert_contains "$workflows_dir/deploy-staging.yml" "expected_path='/www/wwwroot/chantier-staging.c2me.ovh'" "Chemin staging du workflow"
assert_contains "$workflows_dir/deploy-production.yml" "expected_path='/www/wwwroot/chantier.c2me.fr'" "Chemin production du workflow"
assert_not_contains "$workflows_dir/deploy-staging.yml" "expected_path='/www/wwwroot/chantier-staging'" "Ancien chemin staging absent du workflow"
assert_not_contains "$workflows_dir/deploy-production.yml" "expected_path='/www/wwwroot/chantier'" "Ancien chemin production absent du workflow"
assert_not_contains "$remote_deploy" "readonly STAGING_ROOT='/www/wwwroot/chantier-staging'" "Ancien chemin staging absent du script"
assert_not_contains "$remote_deploy" "readonly PRODUCTION_ROOT='/www/wwwroot/chantier'" "Ancien chemin production absent du script"

run_fails_with_message "Ancien chemin staging refusé" "chemin obsolète refusé" \
  run_deploy staging /www/wwwroot/chantier-staging "$deploy_sha" "$work_dir/deploy-pkg/package.tar.gz"

run_fails_with_message "Ancien chemin production refusé" "chemin obsolète refusé" \
  run_deploy production /www/wwwroot/chantier "$deploy_sha" "$work_dir/deploy-pkg/package.tar.gz"

run_fails_with_message "Ancien chemin production refusé en staging" "chemin obsolète refusé" \
  run_deploy staging /www/wwwroot/chantier "$deploy_sha" "$work_dir/deploy-pkg/package.tar.gz"

run_fails_with_message "Ancien chemin staging refusé en production" "chemin obsolète refusé" \
  run_deploy production /www/wwwroot/chantier-staging "$deploy_sha" "$work_dir/deploy-pkg/package.tar.gz"

run_fails_with_message "Contrôle post-déploiement : ancien chemin refusé" "chemin obsolète refusé" \
  bash "$remote_check" --environment staging --release-id "v0.2.0-rc.1-123-1" \
    --version v0.2.0-rc.1 --commit "$deploy_commit" --sha256 "$deploy_sha" \
    --expected-path /www/wwwroot/chantier-staging --dry-run

run_fails_with_message "Contrôle post-déploiement : chemin croisé refusé" "chemin cible refusé" \
  bash "$remote_check" --environment production --release-id "v0.2.0-123-1" \
    --version v0.2.0 --commit "$deploy_commit" --sha256 "$deploy_sha" \
    --expected-path /www/wwwroot/chantier-staging.c2me.ovh --dry-run

# 6.0bis Isolation des comptes SSH : hors dry-run, un compte qui ne correspond
# pas à l'environnement est refusé avant toute écriture.
run_fails_with_message "Compte non autorisé refusé en staging" "utilisateur refusé pour staging" \
  bash "$remote_deploy" --environment staging \
    --expected-path /www/wwwroot/chantier-staging.c2me.ovh

run_fails_with_message "Compte non autorisé refusé en production" "utilisateur refusé pour production" \
  bash "$remote_deploy" --environment production \
    --expected-path /www/wwwroot/chantier.c2me.fr

if grep -Fq '[[ "$actual_user" == "$expected_user" ]]' "$remote_deploy" \
  && grep -Fq '[[ "$actual_user" == "$expected_user" ]]' "$remote_check"; then
  pass
else
  fail "Les deux scripts doivent contrôler l'identité du compte de déploiement."
fi

# 6.1 Contrôle du binaire PHP 8.4.
fake_php_dir="$work_dir/php"
mkdir -p "$fake_php_dir"

printf '#!/usr/bin/env bash\necho 8.4.27\n' > "$fake_php_dir/php84"
printf '#!/usr/bin/env bash\necho 8.3.9\n' > "$fake_php_dir/php83"
chmod +x "$fake_php_dir/php84" "$fake_php_dir/php83"

DEPLOY_PHP_BIN="$fake_php_dir/php84" bash "$remote_deploy" \
  --environment staging --expected-path /www/wwwroot/chantier-staging.c2me.ovh --preflight \
  > "$work_dir/preflight.out" 2>&1
pass
assert_contains "$work_dir/preflight.out" "php-version=8.4.27" "Contrôle PHP 8.4"

run_fails_with_message "PHP 8.3 refusé" "PHP 8.4 requis" \
  env DEPLOY_PHP_BIN="$fake_php_dir/php83" bash "$remote_deploy" \
  --environment production --expected-path /www/wwwroot/chantier.c2me.fr --preflight

run_fails_with_message "Préflight avec chemin interdit refusé" "chemin cible refusé" \
  env DEPLOY_PHP_BIN="$fake_php_dir/php84" bash "$remote_deploy" \
  --environment staging --expected-path /www/wwwroot/chantier.c2me.fr --preflight

# 6.2 Archives malveillantes.
archive_fixture="$script_dir/tests/create-archive-fixture.php"

build_fixture_archive() {
  local file="$1"
  shift

  php "$archive_fixture" "$file" "$@"
  sha256_of "$file"
}

symlink_sha="$(build_fixture_archive "$work_dir/evil-symlink.tar.gz" \
  "file:./artisan" "file:./vendor/autoload.php" "file:./public/index.php" \
  "symlink:./evil:/etc/passwd")"

run_fails_with_message "Archive avec lien symbolique refusée" "lien symbolique" \
  run_deploy staging /www/wwwroot/chantier-staging.c2me.ovh "$symlink_sha" "$work_dir/evil-symlink.tar.gz"

hardlink_sha="$(build_fixture_archive "$work_dir/evil-hardlink.tar.gz" \
  "file:./artisan" "file:./vendor/autoload.php" "file:./public/index.php" \
  "hardlink:./hardlink:./artisan")"

run_fails_with_message "Archive avec lien physique refusée" "lien physique" \
  run_deploy staging /www/wwwroot/chantier-staging.c2me.ovh "$hardlink_sha" "$work_dir/evil-hardlink.tar.gz"

absolute_sha="$(build_fixture_archive "$work_dir/evil-absolute.tar.gz" \
  "file:./artisan" "file:./vendor/autoload.php" "file:./public/index.php" \
  "file:/etc/passwd")"

run_fails_with_message "Archive avec chemin absolu refusée" "chemin absolu" \
  run_deploy staging /www/wwwroot/chantier-staging.c2me.ovh "$absolute_sha" "$work_dir/evil-absolute.tar.gz"

traversal_sha="$(build_fixture_archive "$work_dir/evil-traversal.tar.gz" \
  "file:./artisan" "file:./vendor/autoload.php" "file:./public/index.php" \
  "file:../evil")"

run_fails_with_message "Archive avec traversée de répertoire refusée" "traversée" \
  run_deploy staging /www/wwwroot/chantier-staging.c2me.ovh "$traversal_sha" "$work_dir/evil-traversal.tar.gz"

# 6.3 Politique de permissions de shared/.env.
for mode in 600 640 700 750; do
  if ( source "$remote_deploy"; env_mode_is_secure "$mode" ); then
    pass
  else
    fail "mode $mode : devrait être accepté."
  fi
done

for mode in 660 770; do
  if ( source "$remote_deploy"; env_mode_is_secure "$mode" ); then
    fail "mode $mode : devrait être refusé (écriture de groupe ou accès des autres)."
  else
    pass
  fi
done

if ( source "$remote_check"; env_mode_is_secure 640 ); then pass; else fail "remote-check : mode 640 devrait être accepté."; fi
if ( source "$remote_check"; env_mode_is_secure 660 ); then fail "remote-check : mode 660 devrait être refusé."; else pass; fi
if ( source "$remote_deploy"; env_mode_is_secure "abc" ); then fail "mode invalide : devrait être refusé."; else pass; fi

# 6.3.1 Politique .env : 600 recommandé (PHP-FPM lit la configuration
# compilée), 640 toléré, écriture de groupe et accès des autres refusés.
for script in "$remote_deploy" "$remote_check"; do
  for mode in 600 640; do
    if ( source "$script"; env_mode_is_secure "$mode" ); then
      pass
    else
      fail "$(basename "$script") : le mode $mode doit être accepté."
    fi
  done

  for mode in 660 664 604 0770; do
    if ( source "$script"; env_mode_is_secure "$mode" ); then
      fail "$(basename "$script") : le mode $mode doit être refusé."
    else
      pass
    fi
  done
done

assert_mode_helper() {
  local function="$1"
  local mode="$2"
  local expectation="$3"
  local label="$4"

  if ( source "$remote_deploy"; "$function" "$mode" ); then
    if [[ "$expectation" == "accept" ]]; then pass; else fail "$label : mode $mode aurait dû être refusé."; fi
  else
    if [[ "$expectation" == "reject" ]]; then pass; else fail "$label : mode $mode aurait dû être accepté."; fi
  fi
}

assert_mode_helper mode_denies_access_to_others 2770 accept "Aucun accès des autres"
assert_mode_helper mode_denies_access_to_others 2750 accept "Aucun accès des autres"
assert_mode_helper mode_denies_access_to_others 777 reject "Aucun accès des autres"
assert_mode_helper mode_denies_access_to_others 775 reject "Aucun accès des autres"
assert_mode_helper mode_denies_access_to_others 2777 reject "Aucun accès des autres"
assert_mode_helper mode_grants_group_access 2750 accept "Lecture et traversée du groupe"
assert_mode_helper mode_grants_group_access 2770 accept "Lecture et traversée du groupe"
assert_mode_helper mode_grants_group_access 700 reject "Lecture et traversée du groupe"
assert_mode_helper mode_grants_group_access 705 reject "Lecture et traversée du groupe"
assert_mode_helper mode_is_group_writable 2770 accept "Écriture du groupe"
assert_mode_helper mode_is_group_writable 2750 reject "Écriture du groupe"
assert_mode_helper mode_is_group_writable 700 reject "Écriture du groupe"
assert_mode_helper mode_is_group_writable "abc" reject "Mode invalide"

for legacy in /www/wwwroot/chantier-staging /www/wwwroot/chantier; do
  if ( source "$remote_deploy"; path_is_legacy "$legacy" ); then
    pass
  else
    fail "Chemin obsolète non reconnu : $legacy"
  fi

  if ( source "$remote_check"; path_is_legacy "$legacy" ); then
    pass
  else
    fail "Chemin obsolète non reconnu par le contrôle : $legacy"
  fi
done

if ( source "$remote_deploy"; path_is_legacy /www/wwwroot/chantier-staging.c2me.ovh ); then
  fail "Le chemin aaPanel staging ne doit pas être considéré comme obsolète."
else
  pass
fi

if ( source "$remote_deploy"; path_is_legacy /www/wwwroot/chantier.c2me.fr ); then
  fail "Le chemin aaPanel production ne doit pas être considéré comme obsolète."
else
  pass
fi

# 6.3bis Journalisation obligatoire dès que shared existe.
prepare_logging_check() {
  local case_dir="$1"
  local expected="$2"

  (
    source "$remote_deploy"
    root="$case_dir"
    shared="$case_dir/shared"
    prepare_logging
    [[ "$log_ready" -eq "$expected" ]]
  ) >/dev/null 2>&1
}

logging_case="$work_dir/log-absent"
rm -rf "$logging_case"
mkdir -p "$logging_case"
if prepare_logging_check "$logging_case" 0; then pass; else fail "shared absent : pré-déploiement attendu."; fi
[[ ! -e "$logging_case/shared/deployment.log" ]] && pass || fail "shared absent : un journal a été créé."

logging_case="$work_dir/log-no-file"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared"
if prepare_logging_check "$logging_case" 1; then pass; else fail "journal absent avec shared inscriptible : journalisation attendue."; fi
if [[ -f "$logging_case/shared/deployment.log" ]]; then pass; else fail "journal absent : le journal n'a pas été créé."; fi
assert_contains "$logging_case/shared/deployment.log" '"status":"start"' "Journalisation d'ouverture"

logging_case="$work_dir/log-writable"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared"
printf 'log\n' > "$logging_case/shared/deployment.log"
chmod 600 "$logging_case/shared/deployment.log"
if prepare_logging_check "$logging_case" 1; then pass; else fail "journal inscriptible refusé."; fi
assert_contains "$logging_case/shared/deployment.log" '"status":"start"' "Journalisation d'ouverture"

logging_case="$work_dir/log-symlink"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared"
MSYS=winsymlinks:nativestrict ln -s /etc/passwd "$logging_case/shared/deployment.log"
if prepare_logging_check "$logging_case" 1; then fail "journal symbolique accepté."; else pass; fi

logging_case="$work_dir/log-dangling-symlink"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$logging_case/missing-log" "$logging_case/shared/deployment.log"
if prepare_logging_check "$logging_case" 1; then fail "journal symbolique cassé accepté."; else pass; fi

logging_case="$work_dir/log-directory"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared/deployment.log"
if prepare_logging_check "$logging_case" 1; then fail "journal répertoire accepté."; else pass; fi

logging_case="$work_dir/log-readonly"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared"
printf 'log\n' > "$logging_case/shared/deployment.log"
chmod 400 "$logging_case/shared/deployment.log"
if [[ -w "$logging_case/shared/deployment.log" ]]; then
  skip "journal non inscriptible non simulable sur ce système."
else
  if prepare_logging_check "$logging_case" 1; then fail "journal non inscriptible accepté."; else pass; fi
fi
chmod 600 "$logging_case/shared/deployment.log" 2>/dev/null || true

logging_case="$work_dir/log-unwritable-directory"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared"
printf 'log\n' > "$logging_case/shared/deployment.log"
chmod 000 "$logging_case/shared/deployment.log"
if [[ -w "$logging_case/shared/deployment.log" ]]; then
  skip "journal sans permission non simulable sur ce système."
else
  if prepare_logging_check "$logging_case" 1; then fail "journal sans permission accepté."; else pass; fi
fi
chmod 600 "$logging_case/shared/deployment.log" 2>/dev/null || true

logging_case="$work_dir/shared-readonly"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared"
chmod 500 "$logging_case/shared"
if [[ -w "$logging_case/shared" ]]; then
  skip "shared non inscriptible non simulable sur ce système."
else
  if prepare_logging_check "$logging_case" 0; then fail "shared non inscriptible accepté."; else pass; fi
fi
chmod 700 "$logging_case/shared" 2>/dev/null || true

logging_case="$work_dir/shared-symlink"
rm -rf "$logging_case"
mkdir -p "$logging_case/real-shared"
MSYS=winsymlinks:nativestrict ln -s "$logging_case/real-shared" "$logging_case/shared"
if prepare_logging_check "$logging_case" 1; then fail "shared symbolique accepté."; else pass; fi

logging_case="$work_dir/shared-dangling-symlink"
rm -rf "$logging_case"
mkdir -p "$logging_case"
MSYS=winsymlinks:nativestrict ln -s "$logging_case/missing-shared" "$logging_case/shared"
if prepare_logging_check "$logging_case" 0; then fail "shared symbolique cassé accepté."; else pass; fi

logging_case="$work_dir/shared-file"
rm -rf "$logging_case"
mkdir -p "$logging_case"
printf 'not a directory\n' > "$logging_case/shared"
if prepare_logging_check "$logging_case" 0; then fail "shared fichier accepté."; else pass; fi

# La journalisation ne touche ni .env ni storage.
logging_case="$work_dir/log-preserves-secrets"
rm -rf "$logging_case"
mkdir -p "$logging_case/shared/storage/app"
printf 'APP_ENV=staging\nAPP_KEY=base64:test\n' > "$logging_case/shared/.env"
printf 'donnée\n' > "$logging_case/shared/storage/app/keep.txt"
chmod 600 "$logging_case/shared/.env"
env_before="$(sha256_of "$logging_case/shared/.env")"
storage_before="$(sha256_of "$logging_case/shared/storage/app/keep.txt")"
if prepare_logging_check "$logging_case" 1; then pass; else fail "journalisation avec shared valide refusée."; fi
[[ "$(sha256_of "$logging_case/shared/.env")" == "$env_before" ]] \
  && pass || fail ".env modifié par la journalisation."
[[ "$(sha256_of "$logging_case/shared/storage/app/keep.txt")" == "$storage_before" ]] \
  && pass || fail "storage modifié par la journalisation."

# 6.3ter Redémarrage des workers : uniquement après activation de current.
queue_php_mock="$work_dir/php-queue-mock"
cat > "$queue_php_mock" <<'QUEUE_PHP'
#!/usr/bin/env bash
printf '%s|%s\n' "$(pwd -P)" "$*" >> "$QUEUE_PHP_LOG"
exit "${QUEUE_PHP_EXIT:-0}"
QUEUE_PHP
chmod +x "$queue_php_mock"

queue_success_case="$work_dir/queue-success"
rm -rf "$queue_success_case"
mkdir -p "$queue_success_case/releases/new" "$queue_success_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$queue_success_case/releases/new" "$queue_success_case/current"
queue_success_log="$work_dir/queue-success-php.log"
: > "$queue_success_log"

if (
  source "$remote_deploy"
  root="$queue_success_case"
  shared="$queue_success_case/shared"
  release_id="queue-success"
  release_dir="$queue_success_case/releases/new"
  activated=1
  queue_restart="true"
  php_bin="$queue_php_mock"
  export QUEUE_PHP_LOG="$queue_success_log"
  restart_workers_after_activation
) >/dev/null 2>&1; then
  pass
else
  fail "queue:restart aurait dû réussir après activation."
fi

queue_success_calls="$(wc -l < "$queue_success_log" | tr -d ' ')"
if [[ "$queue_success_calls" -eq 1 ]]; then pass; else fail "queue:restart doit être appelé exactement une fois (appels : $queue_success_calls)."; fi

queue_success_expected_cwd="$(cd "$queue_success_case/releases/new" && pwd -P)"
queue_success_line="$(cat "$queue_success_log")"
if [[ "$queue_success_line" == "$queue_success_expected_cwd|artisan queue:restart" ]]; then
  pass
else
  fail "queue:restart doit être exécuté depuis la nouvelle release (obtenu : $queue_success_line)."
fi

# Avant activation, aucun appel ne doit partir même si current pointe déjà.
queue_before_case="$work_dir/queue-before-activation"
rm -rf "$queue_before_case"
mkdir -p "$queue_before_case/releases/new" "$queue_before_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$queue_before_case/releases/new" "$queue_before_case/current"
queue_before_log="$work_dir/queue-before-php.log"
: > "$queue_before_log"

if (
  source "$remote_deploy"
  root="$queue_before_case"
  shared="$queue_before_case/shared"
  release_id="queue-before"
  release_dir="$queue_before_case/releases/new"
  activated=0
  queue_restart="true"
  php_bin="$queue_php_mock"
  export QUEUE_PHP_LOG="$queue_before_log"
  restart_workers_after_activation
) >/dev/null 2>&1; then
  fail "queue:restart a été accepté avant activation."
else
  pass
fi

if [[ -s "$queue_before_log" ]]; then fail "queue:restart a été exécuté avant activation."; else pass; fi

# Activation revendiquée mais current encore sur l'ancienne release : refus.
queue_mismatch_case="$work_dir/queue-current-mismatch"
rm -rf "$queue_mismatch_case"
mkdir -p "$queue_mismatch_case/releases/new" "$queue_mismatch_case/releases/old" "$queue_mismatch_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$queue_mismatch_case/releases/old" "$queue_mismatch_case/current"
queue_mismatch_log="$work_dir/queue-mismatch-php.log"
: > "$queue_mismatch_log"

if (
  source "$remote_deploy"
  root="$queue_mismatch_case"
  shared="$queue_mismatch_case/shared"
  release_id="queue-mismatch"
  release_dir="$queue_mismatch_case/releases/new"
  activated=1
  queue_restart="true"
  php_bin="$queue_php_mock"
  export QUEUE_PHP_LOG="$queue_mismatch_log"
  restart_workers_after_activation
) >/dev/null 2>&1; then
  fail "queue:restart a été accepté alors que current ne pointe pas vers la nouvelle release."
else
  pass
fi

if [[ -s "$queue_mismatch_log" ]]; then fail "queue:restart a été exécuté depuis une release non active."; else pass; fi

# DEPLOY_QUEUE_RESTART=false : aucun appel.
queue_disabled_case="$work_dir/queue-disabled"
rm -rf "$queue_disabled_case"
mkdir -p "$queue_disabled_case/releases/new" "$queue_disabled_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$queue_disabled_case/releases/new" "$queue_disabled_case/current"
queue_disabled_log="$work_dir/queue-disabled-php.log"
: > "$queue_disabled_log"

if (
  source "$remote_deploy"
  root="$queue_disabled_case"
  shared="$queue_disabled_case/shared"
  release_id="queue-disabled"
  release_dir="$queue_disabled_case/releases/new"
  activated=1
  queue_restart="false"
  php_bin="$queue_php_mock"
  export QUEUE_PHP_LOG="$queue_disabled_log"
  restart_workers_after_activation
) >/dev/null 2>&1; then
  pass
else
  fail "queue:restart désactivé ne doit pas échouer."
fi

if [[ -s "$queue_disabled_log" ]]; then fail "queue:restart a été exécuté alors que DEPLOY_QUEUE_RESTART=false."; else pass; fi

# Le point d'appel de production doit rester situé après le passage à
# `activated=1` : la fonction vérifie ensuite que current pointe vers la
# nouvelle release, donc les deux protections sont complémentaires.
activation_line="$(grep -n '^  activated=1$' "$remote_deploy" | head -n 1 | cut -d: -f1)"
restart_call_line="$(grep -n '^  restart_workers_after_activation$' "$remote_deploy" | head -n 1 | cut -d: -f1)"

if [[ -n "$activation_line" && -n "$restart_call_line" && "$restart_call_line" -gt "$activation_line" ]]; then
  pass
else
  fail "L'appel à queue:restart doit être placé après activated=1 dans le script."
fi

# Échec après activation : code non nul, journal distinct, release conservée.
queue_failure_case="$work_dir/queue-failure"
rm -rf "$queue_failure_case"
mkdir -p "$queue_failure_case/releases/new" "$queue_failure_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$queue_failure_case/releases/new" "$queue_failure_case/current"
queue_failure_log="$work_dir/queue-failure-php.log"
: > "$queue_failure_log"
queue_failure_status=0

(
  source "$remote_deploy"
  root="$queue_failure_case"
  shared="$queue_failure_case/shared"
  release_id="queue-failure"
  release_dir="$queue_failure_case/releases/new"
  activated=1
  queue_restart="true"
  php_bin="$queue_php_mock"
  export QUEUE_PHP_LOG="$queue_failure_log"
  export QUEUE_PHP_EXIT=1
  install_traps
  prepare_logging
  restart_workers_after_activation
) > "$work_dir/queue-failure.out" 2>&1 || queue_failure_status=$?

if [[ "$queue_failure_status" -ne 0 ]]; then pass; else fail "Un échec de queue:restart doit retourner un code non nul."; fi

if [[ -d "$queue_failure_case/releases/new" ]]; then pass; else fail "La release activée a été supprimée après un échec de queue:restart."; fi
if [[ "$(readlink -f "$queue_failure_case/current")" == "$(readlink -f "$queue_failure_case/releases/new")" ]]; then
  pass
else
  fail "current ne pointe plus vers la release activée après un échec de queue:restart."
fi

queue_failure_calls="$(wc -l < "$queue_failure_log" | tr -d ' ')"
if [[ "$queue_failure_calls" -eq 1 ]]; then pass; else fail "queue:restart doit être tenté une seule fois en cas d'échec (tentatives : $queue_failure_calls)."; fi

if [[ -f "$queue_failure_case/shared/deployment.log" ]]; then pass; else fail "L'échec de queue:restart doit être journalisé."; fi
assert_contains "$queue_failure_case/shared/deployment.log" '"status":"activated-queue-restart-failed"' "Statut d'échec de redémarrage"
assert_contains "$queue_failure_case/shared/deployment.log" '"status":"start"' "Journalisation d'ouverture après activation"
assert_not_contains "$queue_failure_case/shared/deployment.log" '"status":"success"' "Absence de succès lorsque le redémarrage échoue"

# 6.3quater Intégration : préparation finale, publication, activation,
# redémarrage et journalisation exécutés par la fonction réelle du script.
integration_php_mock="$work_dir/php-integration-mock"
cat > "$integration_php_mock" <<'INTEGRATION_PHP'
#!/usr/bin/env bash
printf '%s|%s|%s\n' \
  "$(pwd -P)" \
  "$*" \
  "$(readlink -f "$INTEGRATION_ROOT/current" 2>/dev/null || true)" \
  >> "$INTEGRATION_PHP_LOG"

case "$*" in
  *"queue:restart"*) status="${INTEGRATION_QUEUE_EXIT:-0}" ;;
  *":cache"*) status="${INTEGRATION_CACHE_EXIT:-0}" ;;
  *) status=0 ;;
esac

if [[ "$status" -eq 0 && "$*" == *"config:cache"* && "${INTEGRATION_SKIP_CONFIG_CACHE:-0}" != "1" ]]; then
  printf '<?php return [];\n' > "$(pwd -P)/bootstrap/cache/config.php"
  chmod "${INTEGRATION_CONFIG_MODE:-0640}" "$(pwd -P)/bootstrap/cache/config.php" 2>/dev/null || true
fi

exit "$status"
INTEGRATION_PHP
chmod +x "$integration_php_mock"

setup_integration_case() {
  local case_dir="$1"
  local incoming="$case_dir/root/releases/.incoming-integration"

  rm -rf "$case_dir"
  mkdir -p \
    "$incoming/vendor" \
    "$incoming/public" \
    "$incoming/bootstrap/cache" \
    "$case_dir/root/releases/old" \
    "$case_dir/root/shared/storage/app/public"

  printf '<?php\n' > "$incoming/artisan"
  printf '<?php\n' > "$incoming/vendor/autoload.php"
  printf '<?php\n' > "$incoming/public/index.php"
  printf 'APP_ENV=staging\nAPP_KEY=base64:test\n' > "$case_dir/root/shared/.env"
  printf 'donnée\n' > "$case_dir/root/shared/storage/app/keep.txt"

  MSYS=winsymlinks:nativestrict ln -s "$case_dir/root/shared/.env" "$incoming/.env"
  MSYS=winsymlinks:nativestrict ln -s "$case_dir/root/shared/storage" "$incoming/storage"
  MSYS=winsymlinks:nativestrict ln -s ../storage/app/public "$incoming/public/storage"
  MSYS=winsymlinks:nativestrict ln -s "$case_dir/root/releases/old" "$case_dir/root/current"

  if [[ "$posix_modes_supported" -eq 1 ]]; then
    chmod 600 "$case_dir/root/shared/.env"
    ( source "$remote_deploy"; apply_release_permissions "$incoming" )
  fi
}

run_integration_case() {
  local case_dir="$1"
  local queue_exit="$2"
  local restart_enabled="$3"
  local php_log="$4"
  local state_file="$5"
  local cache_exit="${6:-0}"
  local skip_config_cache="${7:-0}"
  local config_mode="${8:-0640}"

  (
    source "$remote_deploy"

    root="$case_dir/root"
    shared="$case_dir/root/shared"
    environment="staging"
    release_id="integration-$(basename "$case_dir")"
    version="v0.2.0-rc.1"
    commit_sha="$(fake_sha a)"
    tree_sha="$(fake_sha b)"
    artifact_id="456"
    expected_sha="$(fake_sha256 c)"
    route_cache="true"
    queue_restart="$restart_enabled"
    php_bin="$integration_php_mock"
    php_version="8.4.27"

    incoming_dir="$case_dir/root/releases/.incoming-integration"
    incoming_created=1
    release_created=0
    activated=0
    release_dir="$case_dir/root/releases/new"
    run_token="integration-token-$(basename "$case_dir")"

    claim_created_directory "$incoming_dir"
    install_traps
    prepare_logging

    export INTEGRATION_ROOT="$case_dir/root"
    export INTEGRATION_PHP_LOG="$php_log"
    export INTEGRATION_QUEUE_EXIT="$queue_exit"
    export INTEGRATION_CACHE_EXIT="$cache_exit"
    export INTEGRATION_SKIP_CONFIG_CACHE="$skip_config_cache"
    export INTEGRATION_CONFIG_MODE="$config_mode"

    prepare_and_activate_release

    printf 'activated=%s\nrelease_created=%s\nincoming_created=%s\n' \
      "$activated" "$release_created" "$incoming_created" > "$state_file"
  )
}

# 6.3quater.1 Succès complet avec DEPLOY_QUEUE_RESTART=true.
integration_success_case="$work_dir/integration-success"
setup_integration_case "$integration_success_case"
integration_success_log="$work_dir/integration-success-php.log"
integration_success_state="$work_dir/integration-success-state"
: > "$integration_success_log"
rm -f "$integration_success_state"

integration_success_incoming="$(realpath "$integration_success_case/root/releases/.incoming-integration")"
integration_success_old="$(realpath "$integration_success_case/root/releases/old")"
integration_success_env_sha="$(sha256_of "$integration_success_case/root/shared/.env")"
integration_success_storage_sha="$(sha256_of "$integration_success_case/root/shared/storage/app/keep.txt")"

integration_success_status=0
run_integration_case "$integration_success_case" 0 "true" "$integration_success_log" "$integration_success_state" \
  > "$work_dir/integration-success.out" 2>&1 || integration_success_status=$?

if [[ "$integration_success_status" -eq 0 ]]; then pass; else fail "Le déploiement d'intégration avec queue:restart=true doit réussir."; fi

integration_success_release="$(realpath "$integration_success_case/root/releases/new" 2>/dev/null || true)"

if [[ -f "$integration_success_state" ]]; then pass; else fail "L'état final du déploiement d'intégration est absent."; fi
assert_contains "$integration_success_state" "activated=1" "Activation finale"
assert_contains "$integration_success_state" "release_created=1" "Publication finale"
assert_contains "$integration_success_state" "incoming_created=0" "Répertoire incoming publié"

if [[ -d "$integration_success_release" ]]; then pass; else fail "La release publiée est absente."; fi
if [[ ! -e "$integration_success_case/root/releases/.incoming-integration" ]]; then pass; else fail "Le répertoire incoming existe encore après publication."; fi
if [[ "$(readlink -f "$integration_success_case/root/current")" == "$integration_success_release" ]]; then
  pass
else
  fail "current ne pointe pas vers la nouvelle release après activation."
fi
if [[ -f "$integration_success_release/release.json" ]]; then pass; else fail "release.json est absent de la release publiée."; fi
assert_contains "$integration_success_release/release.json" "\"release\": \"integration-integration-success\"" "Métadonnées de release"
if [[ ! -e "$integration_success_release/.c2me-deploy-owner" ]]; then pass; else fail "Le marqueur de propriété n'a pas été retiré de la release active."; fi

integration_success_calls="$(grep -c '|artisan queue:restart|' "$integration_success_log" || true)"
if [[ "$integration_success_calls" -eq 1 ]]; then pass; else fail "queue:restart doit être appelé une seule fois (appels : $integration_success_calls)."; fi

integration_success_queue_line="$(grep -F '|artisan queue:restart|' "$integration_success_log" || true)"
if [[ "$integration_success_queue_line" == "$integration_success_release|artisan queue:restart|$integration_success_release" ]]; then
  pass
else
  fail "queue:restart doit partir de la nouvelle release et current doit la cibler (obtenu : $integration_success_queue_line)."
fi

if grep -Fq "$integration_success_incoming|artisan config:cache|$integration_success_old" "$integration_success_log"; then pass; else fail "config:cache doit être exécuté dans incoming avant activation."; fi
if grep -Fq "$integration_success_incoming|artisan view:cache|$integration_success_old" "$integration_success_log"; then pass; else fail "view:cache doit être exécuté dans incoming avant activation."; fi
if grep -Fq "$integration_success_incoming|artisan route:cache|$integration_success_old" "$integration_success_log"; then pass; else fail "route:cache doit être exécuté dans incoming avant activation."; fi

integration_queue_line="$(grep -n -F '|artisan queue:restart|' "$integration_success_log" | cut -d: -f1)"
integration_last_cache_line="$(grep -n -E '\|artisan (config|view|route):cache\|' "$integration_success_log" | tail -n 1 | cut -d: -f1)"
if [[ -n "$integration_queue_line" && -n "$integration_last_cache_line" && "$integration_queue_line" -gt "$integration_last_cache_line" ]]; then
  pass
else
  fail "queue:restart doit être exécuté après les caches et la publication."
fi

assert_contains "$integration_success_case/root/shared/deployment.log" '"status":"success"' "Journalisation du succès"
assert_not_contains "$integration_success_case/root/shared/deployment.log" 'queue-restart-failed' "Absence d'échec de redémarrage"
assert_contains "$integration_success_case/root/shared/storage/app/keep.txt" "donnée" "Stockage partagé préservé"

if [[ "$(sha256_of "$integration_success_case/root/shared/.env")" == "$integration_success_env_sha" ]]; then
  pass
else
  fail "Le déploiement ne doit jamais modifier shared/.env."
fi

if [[ "$(sha256_of "$integration_success_case/root/shared/storage/app/keep.txt")" == "$integration_success_storage_sha" ]]; then
  pass
else
  fail "Le déploiement ne doit jamais remplacer le stockage partagé."
fi

if [[ "$posix_modes_supported" -eq 1 ]]; then
  if [[ "$(stat -c '%a' "$integration_success_release")" == '2750' ]]; then
    pass
  else
    fail "La release publiée doit conserver le mode 2750 (obtenu : $(stat -c '%a' "$integration_success_release"))."
  fi

  if [[ "$(stat -c '%a' "$integration_success_release/bootstrap/cache")" == '2770' ]]; then
    pass
  else
    fail "bootstrap/cache de la release publiée doit rester en 2770."
  fi

  if [[ -z "$(find "$integration_success_case/root" ! -type l -perm -0002 -print -quit)" ]]; then
    pass
  else
    fail "Aucun élément déployé ne doit être accessible en écriture aux autres."
  fi

  # La release reste non modifiable par PHP-FPM, hors bootstrap/cache.
  if [[ -z "$(find "$integration_success_release" ! -path '*/bootstrap/cache' ! -path '*/bootstrap/cache/*' ! -type l -perm -0020 -print -quit)" ]]; then
    pass
  else
    fail "Aucun élément de la release hors bootstrap/cache ne doit être inscriptible par le groupe."
  fi

  if [[ -f "$integration_success_release/bootstrap/cache/config.php" ]]; then
    pass
  else
    fail "La configuration compilée doit être présente dans la release activée (politique .env 600)."
  fi

  if [[ "$(stat -c '%a' "$integration_success_release/bootstrap/cache/config.php")" == '640' ]]; then
    pass
  else
    fail "La configuration compilée doit rester lisible par le groupe (0640)."
  fi
fi

# 6.3quater.2 DEPLOY_QUEUE_RESTART=false : aucun appel dans le flux réel.
integration_disabled_case="$work_dir/integration-disabled"
setup_integration_case "$integration_disabled_case"
integration_disabled_log="$work_dir/integration-disabled-php.log"
integration_disabled_state="$work_dir/integration-disabled-state"
: > "$integration_disabled_log"
rm -f "$integration_disabled_state"

integration_disabled_status=0
run_integration_case "$integration_disabled_case" 0 "false" "$integration_disabled_log" "$integration_disabled_state" \
  > "$work_dir/integration-disabled.out" 2>&1 || integration_disabled_status=$?

if [[ "$integration_disabled_status" -eq 0 ]]; then pass; else fail "Le déploiement avec queue:restart=false doit réussir."; fi
if [[ "$(grep -c '|artisan queue:restart|' "$integration_disabled_log" || true)" -eq 0 ]]; then pass; else fail "queue:restart a été exécuté alors que DEPLOY_QUEUE_RESTART=false."; fi
assert_contains "$integration_disabled_state" "activated=1" "Activation finale sans redémarrage"
assert_contains "$integration_disabled_case/root/shared/deployment.log" '"status":"success"' "Journalisation du succès sans redémarrage"

# 6.3quater.3 Échec de queue:restart après activation.
integration_failure_case="$work_dir/integration-failure"
setup_integration_case "$integration_failure_case"
integration_failure_log="$work_dir/integration-failure-php.log"
integration_failure_state="$work_dir/integration-failure-state"
: > "$integration_failure_log"
rm -f "$integration_failure_state"

integration_failure_release="$(realpath -m "$integration_failure_case/root/releases/new")"
integration_failure_old="$(realpath "$integration_failure_case/root/releases/old")"
integration_failure_incoming="$(realpath "$integration_failure_case/root/releases/.incoming-integration")"
integration_failure_status=0

run_integration_case "$integration_failure_case" 1 "true" "$integration_failure_log" "$integration_failure_state" \
  > "$work_dir/integration-failure.out" 2>&1 || integration_failure_status=$?

if [[ "$integration_failure_status" -ne 0 ]]; then pass; else fail "Un échec de queue:restart doit faire échouer le déploiement d'intégration."; fi
if [[ ! -f "$integration_failure_state" ]]; then pass; else fail "L'état final ne doit pas être écrit en cas d'échec."; fi
if [[ -d "$integration_failure_release" ]]; then pass; else fail "La release activée a été supprimée après un échec de queue:restart."; fi
if [[ -d "$integration_failure_old" ]]; then pass; else fail "L'ancienne release a été supprimée après un échec de queue:restart."; fi
if [[ "$(readlink -f "$integration_failure_case/root/current")" == "$integration_failure_release" ]]; then
  pass
else
  fail "current ne pointe plus vers la nouvelle release après un échec de queue:restart."
fi
if [[ -f "$integration_failure_release/release.json" ]]; then pass; else fail "release.json a disparu après un échec de queue:restart."; fi

integration_failure_calls="$(grep -c '|artisan queue:restart|' "$integration_failure_log" || true)"
if [[ "$integration_failure_calls" -eq 1 ]]; then pass; else fail "queue:restart doit être tenté une seule fois en cas d'échec (tentatives : $integration_failure_calls)."; fi

integration_failure_queue_line="$(grep -F '|artisan queue:restart|' "$integration_failure_log" || true)"
if [[ "$integration_failure_queue_line" == "$integration_failure_release|artisan queue:restart|$integration_failure_release" ]]; then
  pass
else
  fail "L'échec doit survenir après activation depuis la nouvelle release (obtenu : $integration_failure_queue_line)."
fi
if grep -Fq "$integration_failure_incoming|artisan config:cache|$integration_failure_old" "$integration_failure_log"; then pass; else fail "Les caches doivent être exécutés avant l'échec de queue:restart."; fi

assert_contains "$integration_failure_case/root/shared/deployment.log" '"status":"start"' "Journalisation d'ouverture de l'échec"
assert_contains "$integration_failure_case/root/shared/deployment.log" '"status":"activated-queue-restart-failed"' "Statut d'échec de redémarrage"
assert_not_contains "$integration_failure_case/root/shared/deployment.log" '"status":"success"' "Absence de succès après échec de redémarrage"
assert_contains "$integration_failure_case/root/shared/storage/app/keep.txt" "donnée" "Stockage partagé préservé après échec"

# 6.3quater.4 Échec avant activation (config:cache) : aucune release publiée,
# current inchangé, répertoire incomplet nettoyé, échec journalisé.
integration_pre_case="$work_dir/integration-cache-failure"
setup_integration_case "$integration_pre_case"
integration_pre_log="$work_dir/integration-cache-failure-php.log"
integration_pre_state="$work_dir/integration-cache-failure-state"
: > "$integration_pre_log"
rm -f "$integration_pre_state"

integration_pre_old="$(realpath "$integration_pre_case/root/releases/old")"
integration_pre_status=0

run_integration_case "$integration_pre_case" 0 "true" "$integration_pre_log" "$integration_pre_state" 1 \
  > "$work_dir/integration-cache-failure.out" 2>&1 || integration_pre_status=$?

if [[ "$integration_pre_status" -ne 0 ]]; then pass; else fail "Un échec de config:cache doit faire échouer le déploiement."; fi
if [[ ! -f "$integration_pre_state" ]]; then pass; else fail "L'état final ne doit pas être écrit après un échec avant activation."; fi
if [[ ! -e "$integration_pre_case/root/releases/new" ]]; then pass; else fail "Aucune release ne doit être publiée après un échec avant activation."; fi
if [[ ! -e "$integration_pre_case/root/releases/.incoming-integration" ]]; then pass; else fail "Le répertoire incomplet doit être nettoyé après un échec avant activation."; fi
if [[ "$(readlink -f "$integration_pre_case/root/current")" == "$integration_pre_old" ]]; then
  pass
else
  fail "current doit rester sur l'ancienne release après un échec avant activation."
fi
if [[ "$(grep -c '|artisan queue:restart|' "$integration_pre_log" || true)" -eq 0 ]]; then
  pass
else
  fail "queue:restart ne doit pas être exécuté après un échec avant activation."
fi
assert_contains "$integration_pre_case/root/shared/deployment.log" '"status":"failure"' "Échec avant activation journalisé"
assert_not_contains "$integration_pre_case/root/shared/deployment.log" '"status":"success"' "Absence de succès après échec avant activation"
assert_contains "$integration_pre_case/root/shared/storage/app/keep.txt" "donnée" "Stockage partagé préservé après échec avant activation"

# 6.3quater.5 config:cache réussit mais ne produit aucune configuration
# compilée : la politique .env 600 ne peut pas être garantie, le déploiement
# doit échouer avant publication.
integration_nocache_case="$work_dir/integration-no-config-cache"
setup_integration_case "$integration_nocache_case"
integration_nocache_log="$work_dir/integration-no-config-cache-php.log"
integration_nocache_state="$work_dir/integration-no-config-cache-state"
: > "$integration_nocache_log"
rm -f "$integration_nocache_state"

integration_nocache_old="$(realpath "$integration_nocache_case/root/releases/old")"
integration_nocache_status=0

run_integration_case "$integration_nocache_case" 0 "false" "$integration_nocache_log" "$integration_nocache_state" 0 1 \
  > "$work_dir/integration-no-config-cache.out" 2>&1 || integration_nocache_status=$?

if [[ "$integration_nocache_status" -ne 0 ]]; then pass; else fail "Une configuration compilée absente doit faire échouer le déploiement."; fi
if [[ ! -e "$integration_nocache_case/root/releases/new" ]]; then pass; else fail "Aucune release ne doit être publiée sans configuration compilée."; fi
if [[ ! -e "$integration_nocache_case/root/releases/.incoming-integration" ]]; then pass; else fail "Le répertoire incomplet doit être nettoyé si la configuration compilée manque."; fi
if [[ "$(readlink -f "$integration_nocache_case/root/current")" == "$integration_nocache_old" ]]; then
  pass
else
  fail "current doit rester sur l'ancienne release si la configuration compilée manque."
fi
assert_contains "$work_dir/integration-no-config-cache.out" "configuration compilée absente" "Message de configuration compilée absente"
assert_not_contains "$integration_nocache_case/root/shared/deployment.log" '"status":"success"' "Absence de succès sans configuration compilée"

# 6.3quater.6 Configuration compilée trop permissive (0644) : elle contient des
# secrets, le déploiement doit échouer avant publication.
integration_config_mode_case="$work_dir/integration-config-mode"
setup_integration_case "$integration_config_mode_case"
integration_config_mode_log="$work_dir/integration-config-mode-php.log"
integration_config_mode_state="$work_dir/integration-config-mode-state"
: > "$integration_config_mode_log"
rm -f "$integration_config_mode_state"

integration_config_mode_old="$(realpath "$integration_config_mode_case/root/releases/old")"
integration_config_mode_status=0

run_integration_case "$integration_config_mode_case" 0 "false" "$integration_config_mode_log" "$integration_config_mode_state" 0 0 0644 \
  > "$work_dir/integration-config-mode.out" 2>&1 || integration_config_mode_status=$?

if [[ "$integration_config_mode_status" -ne 0 ]]; then pass; else fail "Une configuration compilée en 0644 doit faire échouer le déploiement."; fi
if [[ ! -e "$integration_config_mode_case/root/releases/new" ]]; then pass; else fail "Aucune release ne doit être publiée avec une configuration compilée trop permissive."; fi
if [[ "$(readlink -f "$integration_config_mode_case/root/current")" == "$integration_config_mode_old" ]]; then
  pass
else
  fail "current doit rester sur l'ancienne release si la configuration compilée est trop permissive."
fi
assert_contains "$work_dir/integration-config-mode.out" "configuration compilée accessible aux autres" "Message de configuration compilée trop permissive"

# 6.3quinquies Modèle de permissions aaPanel : racines, shared, storage,
# bootstrap/cache et release. Les modes ne sont vérifiés que si le système de
# fichiers applique réellement les permissions POSIX.
setup_permissions_layout() {
  local base="$1"

  rm -rf "$base"
  mkdir -p "$base/releases" "$base/shared/storage/app/public"
  printf 'APP_ENV=staging\nAPP_KEY=base64:test\n' > "$base/shared/.env"
  chmod 2770 "$base" "$base/releases" "$base/shared" "$base/shared/storage"
  chmod 600 "$base/shared/.env"
}

verify_layout_case() {
  local base="$1"

  (
    source "$remote_deploy"
    root="$base"
    shared="$base/shared"
    verify_shared_layout_permissions
  )
}

setup_release_case() {
  local base="$1"

  rm -rf "$base"
  mkdir -p "$base/public"
  printf '<?php\n' > "$base/artisan"
  printf '<?php\n' > "$base/public/index.php"
  chmod 750 "$base"
  chmod 640 "$base/artisan" "$base/public/index.php"
}

layout_supported=1
if [[ "$posix_modes_supported" -ne 1 ]]; then
  layout_supported=0
fi

permissions_layout="$work_dir/permissions-layout"
setup_permissions_layout "$permissions_layout"

if [[ "$(stat -c '%a' "$permissions_layout" 2>/dev/null || true)" != '2770' ]]; then
  layout_supported=0
fi

if [[ "$layout_supported" -ne 1 ]]; then
  skip "Modes POSIX non appliqués par ce système de fichiers : assertions de permissions ignorées."
else
  if verify_layout_case "$permissions_layout" >/dev/null 2>&1; then
    pass
  else
    fail "Une arborescence conforme (2770, .env 600) doit être acceptée."
  fi

  run_fails_with_message "Racine accessible aux autres refusée" "racine accessible aux autres" \
    env BASE="$permissions_layout" bash -c '
      source "$1"
      root="$BASE"; shared="$BASE/shared"
      chmod 2777 "$BASE"
      verify_shared_layout_permissions
    ' bash "$remote_deploy"

  chmod 2770 "$permissions_layout"

  run_fails_with_message "Releases accessibles aux autres refusées" "releases accessible aux autres" \
    env BASE="$permissions_layout" bash -c '
      source "$1"
      root="$BASE"; shared="$BASE/shared"
      chmod 2775 "$BASE/releases"
      verify_shared_layout_permissions
    ' bash "$remote_deploy"

  chmod 2770 "$permissions_layout/releases"

  run_fails_with_message "Shared non accessible au groupe refusé" "shared non accessible au groupe" \
    env BASE="$permissions_layout" bash -c '
      source "$1"
      root="$BASE"; shared="$BASE/shared"
      chmod 2700 "$BASE/shared"
      verify_shared_layout_permissions
    ' bash "$remote_deploy"

  chmod 2770 "$permissions_layout/shared"
  chmod 2770 "$permissions_layout/shared/storage"
  chmod 2770 "$permissions_layout/releases"

  if [[ "$(stat -c '%a' "$permissions_layout/shared/storage")" == '2770' ]]; then
    pass
  else
    fail "Le stockage partagé doit conserver le setgid et l'écriture de groupe (2770)."
  fi

  run_fails_with_message "Stockage non inscriptible par le groupe refusé" "non inscriptible par le groupe" \
    env BASE="$permissions_layout" bash -c '
      source "$1"
      root="$BASE"; shared="$BASE/shared"
      chmod 2750 "$BASE/shared/storage"
      verify_shared_layout_permissions
    ' bash "$remote_deploy"

  chmod 2770 "$permissions_layout/shared/storage"

  # Les fichiers créés dans le stockage héritent du groupe (setgid) et d'un mode
  # lisible par le groupe seulement (umask 027).
  storage_probe="$permissions_layout/shared/storage/group-probe.txt"
  ( umask 027; printf 'sonde\n' > "$storage_probe" )
  storage_dir_group="$(stat -c '%g' "$permissions_layout/shared/storage")"
  storage_file_group="$(stat -c '%g' "$storage_probe")"
  storage_file_mode="$(stat -c '%a' "$storage_probe")"

  if [[ "$storage_file_group" == "$storage_dir_group" ]]; then
    pass
  else
    fail "Un fichier créé dans storage doit hériter du groupe du répertoire (setgid)."
  fi

  if [[ "$storage_file_mode" == '640' ]]; then
    pass
  else
    fail "Un fichier créé avec umask 027 dans storage doit être en 0640 (obtenu : $storage_file_mode)."
  fi

  rm -f "$storage_probe"

  if verify_layout_case "$permissions_layout" >/dev/null 2>&1; then
    pass
  else
    fail "Un .env en 600 doit être accepté (configuration compilée)."
  fi

  chmod 640 "$permissions_layout/shared/.env"

  if verify_layout_case "$permissions_layout" >/dev/null 2>&1; then
    pass
  else
    fail "Un .env en 640 doit rester accepté."
  fi

  run_fails_with_message ".env en 660 refusé (écriture de groupe)" "trop permissives" \
    env BASE="$permissions_layout" bash -c '
      source "$1"
      root="$BASE"; shared="$BASE/shared"
      chmod 660 "$BASE/shared/.env"
      verify_shared_layout_permissions
    ' bash "$remote_deploy"

  run_fails_with_message ".env en 664 refusé (accès des autres)" "trop permissives" \
    env BASE="$permissions_layout" bash -c '
      source "$1"
      root="$BASE"; shared="$BASE/shared"
      chmod 664 "$BASE/shared/.env"
      verify_shared_layout_permissions
    ' bash "$remote_deploy"

  run_fails_with_message ".env accessible aux autres refusé" "trop permissives" \
    env BASE="$permissions_layout" bash -c '
      source "$1"
      root="$BASE"; shared="$BASE/shared"
      chmod 644 "$BASE/shared/.env"
      verify_shared_layout_permissions
    ' bash "$remote_deploy"

  chmod 600 "$permissions_layout/shared/.env"

  MSYS=winsymlinks:nativestrict ln -s "$permissions_layout/shared/.env" "$permissions_layout/shared/.env.link" 2>/dev/null || true

  if [[ -L "$permissions_layout/shared/.env.link" ]]; then
    rm -f "$permissions_layout/shared/.env"
    mv "$permissions_layout/shared/.env.link" "$permissions_layout/shared/.env"

    run_fails_with_message ".env symbolique refusé" "symbolique interdit" \
      verify_layout_case "$permissions_layout"

    rm -f "$permissions_layout/shared/.env"
    printf 'APP_ENV=staging\n' > "$permissions_layout/shared/.env"
    chmod 600 "$permissions_layout/shared/.env"
  else
    skip "Liens symboliques non disponibles : contrôle .env symbolique ignoré."
  fi

  permissions_release="$work_dir/permissions-release"
  setup_release_case "$permissions_release"

  if (
    source "$remote_deploy"
    apply_release_permissions "$permissions_release"
    verify_release_permissions "$permissions_release"
  ) >/dev/null 2>&1; then
    pass
  else
    fail "Les permissions de release appliquées doivent être acceptées."
  fi

  if [[ "$(stat -c '%a' "$permissions_release")" == '2750' ]]; then
    pass
  else
    fail "Le répertoire de release doit être en 2750 (obtenu : $(stat -c '%a' "$permissions_release"))."
  fi

  if [[ "$(stat -c '%a' "$permissions_release/bootstrap/cache")" == '2770' ]]; then
    pass
  else
    fail "bootstrap/cache doit être en 2770 (obtenu : $(stat -c '%a' "$permissions_release/bootstrap/cache"))."
  fi

  if [[ -z "$(find "$permissions_release" ! -type l -perm -0002 -print -quit)" ]]; then
    pass
  else
    fail "Aucun élément de la release ne doit être accessible en écriture aux autres."
  fi

  chmod 0750 "$permissions_release/bootstrap/cache"

  run_fails_with_message "bootstrap/cache non inscriptible par le groupe refusé" "non inscriptible par le groupe" \
    env RELEASE="$permissions_release" bash -c '
      source "$1"
      verify_release_permissions "$RELEASE"
    ' bash "$remote_deploy"

  chmod 2770 "$permissions_release/bootstrap/cache"
  chmod 0600 "$permissions_release/artisan"

  run_fails_with_message "artisan illisible par le groupe refusé" "artisan non lisible par le groupe" \
    env RELEASE="$permissions_release" bash -c '
      source "$1"
      verify_release_permissions "$RELEASE"
    ' bash "$remote_deploy"

  chmod 0640 "$permissions_release/artisan"
fi

# 6.4 Nettoyage sécurisé : seuls les répertoires dont cette exécution prouve la
# propriété peuvent être supprimés. Le marqueur de propriété contient le jeton
# unique de l'exécution, jamais un simple nom de chemin.
cleanup_case="$work_dir/cleanup-inactive"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/old" "$cleanup_case/releases/other" "$cleanup_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$cleanup_case/releases/other" "$cleanup_case/current"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  release_dir="$cleanup_case/releases/old"
  release_created=0
  activated=0
  cleanup_incomplete
)
[[ -d "$cleanup_case/releases/old" ]] && pass || fail "Une release inactive préexistante a été supprimée."
[[ -L "$cleanup_case/current" ]] && pass || fail "Le lien current a été supprimé."

cleanup_case="$work_dir/cleanup-active"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/old" "$cleanup_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$cleanup_case/releases/old" "$cleanup_case/current"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  release_dir="$cleanup_case/releases/old"
  release_created=0
  activated=1
  cleanup_incomplete
)
[[ -d "$cleanup_case/releases/old" ]] && pass || fail "Une release active préexistante a été supprimée."

cleanup_case="$work_dir/cleanup-incoming-preexisting"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/.incoming-existing" "$cleanup_case/shared"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  incoming_dir="$cleanup_case/releases/.incoming-existing"
  incoming_created=0
  cleanup_incomplete
)
[[ -d "$cleanup_case/releases/.incoming-existing" ]] && pass || fail "Un répertoire .incoming préexistant a été supprimé."

cleanup_case="$work_dir/cleanup-incoming-created"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/.incoming-created" "$cleanup_case/shared"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  run_token="cleanup-token"
  claim_created_directory "$cleanup_case/releases/.incoming-created"
  incoming_dir="$cleanup_case/releases/.incoming-created"
  incoming_created=1
  cleanup_incomplete
)
[[ ! -d "$cleanup_case/releases/.incoming-created" ]] && pass || fail "Le répertoire .incoming créé n'a pas été nettoyé."

# Fenêtre entre création et positionnement de l'indicateur : le marqueur suffit.
cleanup_case="$work_dir/cleanup-incoming-window"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/.incoming-window" "$cleanup_case/shared"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  run_token="window-token"
  claim_created_directory "$cleanup_case/releases/.incoming-window"
  incoming_dir="$cleanup_case/releases/.incoming-window"
  incoming_created=0
  cleanup_incomplete
)
[[ ! -d "$cleanup_case/releases/.incoming-window" ]] \
  && pass || fail "Le répertoire créé dans la fenêtre d'indicateur n'a pas été nettoyé."

# Marqueur absent ou étranger : jamais de suppression, résidu journalisé.
cleanup_case="$work_dir/cleanup-incoming-unowned"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/.incoming-unowned" "$cleanup_case/shared"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  incoming_dir="$cleanup_case/releases/.incoming-unowned"
  incoming_created=1
  cleanup_incomplete
) > "$work_dir/cleanup-unowned.err" 2>&1
[[ -d "$cleanup_case/releases/.incoming-unowned" ]] && pass || fail "Un répertoire non prouvé a été supprimé."
assert_contains "$work_dir/cleanup-unowned.err" "résidu conservé" "Résidu non prouvé journalisé"

cleanup_case="$work_dir/cleanup-incoming-foreign"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/.incoming-foreign" "$cleanup_case/shared"
printf 'autre-exécution\n' > "$cleanup_case/releases/.incoming-foreign/.c2me-deploy-owner"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  run_token="cleanup-token"
  incoming_dir="$cleanup_case/releases/.incoming-foreign"
  incoming_created=1
  cleanup_incomplete
)
[[ -d "$cleanup_case/releases/.incoming-foreign" ]] && pass || fail "Un répertoire d'une autre exécution a été supprimé."

cleanup_case="$work_dir/cleanup-release-created"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/active" "$cleanup_case/releases/new" "$cleanup_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$cleanup_case/releases/active" "$cleanup_case/current"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  run_token="cleanup-token"
  claim_created_directory "$cleanup_case/releases/new"
  release_dir="$cleanup_case/releases/new"
  release_created=1
  activated=0
  cleanup_incomplete
)
[[ ! -d "$cleanup_case/releases/new" ]] && pass || fail "La release créée mais non activée n'a pas été nettoyée."
[[ -d "$cleanup_case/releases/active" ]] && pass || fail "La release active a été supprimée lors du nettoyage."

cleanup_case="$work_dir/cleanup-release-active"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/new" "$cleanup_case/shared"
MSYS=winsymlinks:nativestrict ln -s "$cleanup_case/releases/new" "$cleanup_case/current"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  run_token="cleanup-token"
  claim_created_directory "$cleanup_case/releases/new"
  release_dir="$cleanup_case/releases/new"
  release_created=1
  activated=1
  cleanup_incomplete
)
[[ -d "$cleanup_case/releases/new" ]] && pass || fail "La release activée a été supprimée."

cleanup_case="$work_dir/cleanup-release-foreign"
rm -rf "$cleanup_case"
mkdir -p "$cleanup_case/releases/new" "$cleanup_case/shared"
printf 'autre-exécution\n' > "$cleanup_case/releases/new/.c2me-deploy-owner"
(
  source "$remote_deploy"
  root="$cleanup_case"
  shared="$cleanup_case/shared"
  run_token="cleanup-token"
  release_dir="$cleanup_case/releases/new"
  release_created=1
  activated=0
  cleanup_incomplete
)
[[ -d "$cleanup_case/releases/new" ]] && pass || fail "Une release d'une autre exécution a été supprimée."

# 6.5 Interruptions : les traps nettoient uniquement les répertoires créés.
signal_case="$work_dir/signal-term"
rm -rf "$signal_case"
mkdir -p "$signal_case/releases" "$signal_case/shared"
signal_status=0
(
  source "$remote_deploy"
  root="$signal_case"
  shared="$signal_case/shared"
  run_token="signal-token"
  incoming_dir="$signal_case/releases/.incoming-signal"
  mkdir -p "$incoming_dir"
  claim_created_directory "$incoming_dir"
  incoming_created=1
  install_traps
  kill -TERM "$BASHPID"
  sleep 5
) >/dev/null 2>&1 || signal_status=$?
[[ "$signal_status" -eq 143 ]] && pass || fail "TERM : code de sortie inattendu ($signal_status)."
[[ ! -d "$signal_case/releases/.incoming-signal" ]] && pass || fail "TERM : le répertoire créé n'a pas été nettoyé."

signal_case="$work_dir/signal-term-preexisting"
rm -rf "$signal_case"
mkdir -p "$signal_case/releases/.incoming-existing" "$signal_case/shared"
(
  source "$remote_deploy"
  root="$signal_case"
  shared="$signal_case/shared"
  incoming_dir="$signal_case/releases/.incoming-existing"
  incoming_created=0
  install_traps
  kill -TERM "$BASHPID"
  sleep 5
) >/dev/null 2>&1 || true
[[ -d "$signal_case/releases/.incoming-existing" ]] && pass || fail "TERM : un répertoire préexistant a été supprimé."

for signal_name in HUP INT; do
  signal_case="$work_dir/signal-${signal_name}"
  rm -rf "$signal_case"
  mkdir -p "$signal_case/releases" "$signal_case/shared"
  (
    source "$remote_deploy"
    root="$signal_case"
    shared="$signal_case/shared"
    run_token="signal-token"
    incoming_dir="$signal_case/releases/.incoming-signal"
    mkdir -p "$incoming_dir"
    claim_created_directory "$incoming_dir"
    incoming_created=1
    install_traps
    kill -"$signal_name" "$BASHPID"
    sleep 5
  ) >/dev/null 2>&1 || true
  [[ ! -d "$signal_case/releases/.incoming-signal" ]] && pass || fail "$signal_name : le répertoire créé n'a pas été nettoyé."
done

# 6.6 Sections critiques : les signaux sont ignorés entre création et indicateur.
for signal_name in HUP INT TERM; do
  mask_case="$work_dir/mask-${signal_name}"
  rm -rf "$mask_case"
  mkdir -p "$mask_case"
  mask_status=0
  (
    source "$remote_deploy"
    mask_signals
    kill -"$signal_name" "$BASHPID"
    sleep 1
    printf 'survived\n' > "$mask_case/survived"
  ) >/dev/null 2>&1 || mask_status=$?

  if [[ "$mask_status" -eq 0 && -f "$mask_case/survived" ]]; then
    pass
  else
    fail "mask_signals n'a pas ignoré $signal_name (status $mask_status)."
  fi
done

# ---------------------------------------------------------------------------
# 7. Assemblage du paquet
# ---------------------------------------------------------------------------
assemble="$script_dir/package/assemble-package.sh"
source_dir="$work_dir/app"
mkdir -p "$source_dir"/{vendor,public/build,bootstrap,storage/logs,node_modules,tests}
printf '<?php\n' > "$source_dir/artisan"
printf '{}\n' > "$source_dir/composer.json"
printf '{}\n' > "$source_dir/composer.lock"
printf '<?php\n' > "$source_dir/vendor/autoload.php"
printf '<?php\n' > "$source_dir/public/index.php"
printf '{}\n' > "$source_dir/public/build/manifest.json"
printf '<?php\n' > "$source_dir/bootstrap/app.php"
printf 'APP_KEY=secret\n' > "$source_dir/.env"
printf 'log\n' > "$source_dir/storage/logs/laravel.log"
printf 'dep\n' > "$source_dir/node_modules/index.js"
printf '<?php\n' > "$source_dir/tests/ExampleTest.php"

mkdir -p "$source_dir/.idea" "$source_dir/.vscode" "$source_dir/.fleet" "$source_dir/.nova" "$source_dir/.zed"
printf 'ide\n' > "$source_dir/.idea/workspace.xml"
printf 'ide\n' > "$source_dir/.vscode/settings.json"
printf 'ide\n' > "$source_dir/.fleet/settings.json"
printf 'ide\n' > "$source_dir/.nova/workspace.json"
printf 'ide\n' > "$source_dir/.zed/settings.json"
printf '{"secret":"local"}\n' > "$source_dir/.mcp.json"
printf '{}\n' > "$source_dir/boost.json"
printf '{}\n' > "$source_dir/opencode.json"
printf 'local\n' > "$source_dir/CLAUDE.md"
printf 'local\n' > "$source_dir/.phpactor.json"
printf '{}\n' > "$source_dir/auth.json"
printf '{}\n' > "$source_dir/public/fonts-manifest.dev.json"

# Fichiers sensibles et binaires Composer.
printf 'secret\n' > "$source_dir/.envrc"
printf 'secret\n' > "$source_dir/secrets.json"
printf 'secret\n' > "$source_dir/server.pem"
printf 'secret\n' > "$source_dir/app.key"
printf 'secret\n' > "$source_dir/id_rsa"
printf 'secret\n' > "$source_dir/id_ed25519"
printf 'secret\n' > "$source_dir/store.p12"
printf 'secret\n' > "$source_dir/store.pfx"
printf 'secret\n' > "$source_dir/store.jks"
printf 'secret\n' > "$source_dir/server.crt"

# Fichiers applicatifs légitimes qui ne doivent jamais être confondus avec les
# motifs sensibles (noms ou répertoires contenant « key », « secret », etc.).
mkdir -p \
  "$source_dir/config" \
  "$source_dir/database/migrations" \
  "$source_dir/resources/views/secrets" \
  "$source_dir/vendor/laravel/framework/src/Illuminate/Encryption" \
  "$source_dir/vendor/acme/certificates" \
  "$source_dir/public/build/assets"
printf '<?php\n' > "$source_dir/config/keys.php"
printf '<?php\n' > "$source_dir/database/migrations/2026_01_01_000000_create_keys_table.php"
printf 'view\n' > "$source_dir/resources/views/secrets/index.blade.php"
printf '<?php\n' > "$source_dir/vendor/laravel/framework/src/Illuminate/Encryption/Encrypter.php"
printf 'readme\n' > "$source_dir/vendor/acme/certificates/certinfo.txt"
printf 'console.log("keyboard")\n' > "$source_dir/public/build/assets/keyboard-abc.js"

mkdir -p "$source_dir/resources/views" "$source_dir/vendor/bin" "$source_dir/vendor/composer"
printf 'view\n' > "$source_dir/resources/views/welcome.blade.php"
printf 'bin\n' > "$source_dir/vendor/bin/tool"
printf '<?php\n' > "$source_dir/vendor/composer/autoload_real.php"
printf '<?php\n' > "$source_dir/vendor/composer/autoload_static.php"
printf '{}\n' > "$source_dir/vendor/composer/installed.php"
MSYS=winsymlinks:nativestrict ln -s ../autoload.php "$source_dir/vendor/bin/tool-link"

# Contrôles post-assemblage testés directement sur des listes d'entrées : un
# fichier `server.pem` doit être refusé, pas seulement un fichier nommé `.pem`.
postcheck_entries="$work_dir/postcheck-entries.txt"

assert_sensitive_rejected() {
  local entry="$1"
  local label="$2"

  printf '%s\n' "$entry" > "$postcheck_entries"

  if ( source "$assemble"; assert_no_sensitive_entries "$postcheck_entries" ) >/dev/null 2>&1; then
    fail "$label : '$entry' aurait dû être refusé."
  else
    pass
  fi
}

assert_local_rejected() {
  local entry="$1"
  local label="$2"

  printf '%s\n' "$entry" > "$postcheck_entries"

  if ( source "$assemble"; assert_no_local_entries "$postcheck_entries" ) >/dev/null 2>&1; then
    fail "$label : '$entry' aurait dû être refusé."
  else
    pass
  fi
}

assert_sensitive_rejected "./.envrc" "Fichier d'environnement local"
assert_sensitive_rejected "./secrets.json" "Fichier de secrets"
assert_sensitive_rejected "./server.pem" "Certificat PEM"
assert_sensitive_rejected "./resources/views/server.pem" "Certificat PEM imbriqué"
assert_sensitive_rejected "./app.key" "Clé applicative"
assert_sensitive_rejected "./vendor/acme/app.key" "Clé imbriquée"
assert_sensitive_rejected "./id_rsa" "Clé SSH RSA"
assert_sensitive_rejected "./keys/id_rsa.pub" "Clé SSH RSA imbriquée"
assert_sensitive_rejected "./id_ed25519" "Clé SSH Ed25519"
assert_sensitive_rejected "./keys/id_ed25519.pub" "Clé SSH Ed25519 imbriquée"
assert_sensitive_rejected "./store.p12" "Keystore PKCS12"
assert_sensitive_rejected "./store.pfx" "Keystore PFX"
assert_sensitive_rejected "./store.jks" "Keystore JKS"
assert_sensitive_rejected "./server.crt" "Certificat CRT"
assert_local_rejected "./.idea/workspace.xml" "Répertoire IDE"

for allowed in \
  './config/keys.php' \
  './database/migrations/2026_01_01_000000_create_keys_table.php' \
  './resources/views/secrets/index.blade.php' \
  './vendor/laravel/framework/src/Illuminate/Encryption/Encrypter.php' \
  './vendor/acme/certificates/certinfo.txt' \
  './public/build/assets/keyboard-abc.js'; do
  printf '%s\n' "$allowed" > "$postcheck_entries"

  if ( source "$assemble"; assert_no_sensitive_entries "$postcheck_entries" ) >/dev/null 2>&1; then
    pass
  else
    fail "Fichier applicatif légitime refusé par le contrôle sensible : $allowed"
  fi
done

assemble_output="$work_dir/assemble-output"
bash "$assemble" --source "$source_dir" --output-dir "$assemble_output" --tag v0.2.0-rc.1 > "$assemble_output.stdout"

archive="$assemble_output/chantier-v0.2.0-rc.1.tar.gz"

if [[ -f "$archive" ]]; then pass; else fail "L'archive de déploiement doit être créée."; fi
assert_contains "$assemble_output.stdout" "archive_name=chantier-v0.2.0-rc.1.tar.gz" "Assemblage"

if [[ -f "$archive" ]]; then
  assert_contains "$assemble_output.stdout" "sha256=$(sha256_of "$archive")" "Assemblage"
else
  fail "Empreinte du paquet impossible à vérifier : archive absente."
fi

if [[ -f "$archive.sha256" ]]; then pass; else fail "L'empreinte du paquet doit être écrite."; fi

entries_file="$work_dir/entries.txt"
if [[ -f "$archive" ]]; then
  tar -tzf "$archive" > "$entries_file"
else
  : > "$entries_file"
fi
assert_contains "$entries_file" "./artisan" "Contenu du paquet"
assert_contains "$entries_file" "./public/build/manifest.json" "Contenu du paquet"
assert_not_contains "$entries_file" "./.env" "Contenu du paquet"
assert_not_contains "$entries_file" "./node_modules/" "Contenu du paquet"
assert_not_contains "$entries_file" "./storage/" "Contenu du paquet"
assert_not_contains "$entries_file" "./tests/" "Contenu du paquet"
assert_not_contains "$entries_file" "./.idea/" "Exclusion IDE"
assert_not_contains "$entries_file" "./.vscode/" "Exclusion IDE"
assert_not_contains "$entries_file" "./.fleet/" "Exclusion IDE"
assert_not_contains "$entries_file" "./.nova/" "Exclusion IDE"
assert_not_contains "$entries_file" "./.zed/" "Exclusion IDE"
assert_not_contains "$entries_file" "./.mcp.json" "Exclusion configuration locale"
assert_not_contains "$entries_file" "./boost.json" "Exclusion configuration locale"
assert_not_contains "$entries_file" "./opencode.json" "Exclusion configuration locale"
assert_not_contains "$entries_file" "./CLAUDE.md" "Exclusion configuration locale"
assert_not_contains "$entries_file" "./.phpactor.json" "Exclusion configuration locale"
assert_not_contains "$entries_file" "./auth.json" "Exclusion configuration locale"
assert_not_contains "$entries_file" "./public/fonts-manifest.dev.json" "Exclusion manifeste de développement"
assert_not_contains "$entries_file" "./.envrc" "Exclusion fichier d'environnement local"
assert_not_contains "$entries_file" "./secrets.json" "Exclusion secrets"
assert_not_contains "$entries_file" "./server.pem" "Exclusion certificat/clé"
assert_not_contains "$entries_file" "./app.key" "Exclusion clé"
assert_not_contains "$entries_file" "./id_rsa" "Exclusion clé SSH"
assert_not_contains "$entries_file" "./id_ed25519" "Exclusion clé SSH"
assert_not_contains "$entries_file" "./store.p12" "Exclusion keystore"
assert_not_contains "$entries_file" "./store.pfx" "Exclusion keystore"
assert_not_contains "$entries_file" "./store.jks" "Exclusion keystore"
assert_not_contains "$entries_file" "./server.crt" "Exclusion certificat"
assert_not_contains "$entries_file" "./vendor/bin/" "Exclusion binaires Composer"
assert_contains "$entries_file" "./resources/views/welcome.blade.php" "Fichier applicatif conservé"
assert_contains "$entries_file" "./vendor/autoload.php" "Autoload Composer conservé"
assert_contains "$entries_file" "./vendor/composer/autoload_real.php" "Autoloader Composer conservé"
assert_contains "$entries_file" "./vendor/composer/autoload_static.php" "Autoloader Composer conservé"
assert_contains "$entries_file" "./vendor/composer/installed.php" "Inventaire Composer conservé"
assert_contains "$entries_file" "./config/keys.php" "Fichier applicatif « key » conservé"
assert_contains "$entries_file" "./database/migrations/2026_01_01_000000_create_keys_table.php" "Migration « keys » conservée"
assert_contains "$entries_file" "./resources/views/secrets/index.blade.php" "Vue « secrets » conservée"
assert_contains "$entries_file" "./vendor/laravel/framework/src/Illuminate/Encryption/Encrypter.php" "Dépendance Laravel conservée"
assert_contains "$entries_file" "./vendor/acme/certificates/certinfo.txt" "Répertoire « certificates » conservé"
assert_contains "$entries_file" "./public/build/assets/keyboard-abc.js" "Asset Vite conservé"

# Les liens sont refusés dès l'assemblage.
if MSYS=winsymlinks:nativestrict ln -s /etc/passwd "$source_dir/link-escape" 2>/dev/null; then
  run_fails_with_message "Lien symbolique refusé à l'assemblage" "lien symbolique" \
    bash "$assemble" --source "$source_dir" --output-dir "$work_dir/assemble-symlink" --tag v0.2.0-rc.1
  rm -f "$source_dir/link-escape"
else
  fail "Impossible de créer le lien symbolique de test."
fi

if ln "$source_dir/artisan" "$source_dir/hardlink-escape" 2>/dev/null; then
  run_fails_with_message "Lien physique refusé à l'assemblage" "lien physique" \
    bash "$assemble" --source "$source_dir" --output-dir "$work_dir/assemble-hardlink" --tag v0.2.0-rc.1
  rm -f "$source_dir/hardlink-escape"
else
  fail "Impossible de créer le lien physique de test."
fi

# Tags malveillants ou invalides : refus avant toute création de fichier.
for bad_tag in '../../evil' '/tmp/evil' 'v1.0.0/../evil' 'v1.0.0;touch-evil' 'v1.0.0 extra' 'v1.0.0-rc.0' 'v01.0.0' 'v1.0'; do
  run_fails "Tag invalide refusé : $bad_tag" \
    bash "$assemble" --source "$source_dir" --output-dir "$work_dir/assemble-bad-tag" --tag "$bad_tag"
done

[[ ! -d "$work_dir/assemble-bad-tag" ]] && pass || fail "Un tag invalide a créé un répertoire de sortie."
[[ ! -e "$work_dir/touch-evil" ]] && pass || fail "Un tag invalide a exécuté une commande."

bash "$assemble" --source "$source_dir" --output-dir "$work_dir/assemble-stable" --tag v1.0.0 >/dev/null
pass

rm -rf "$source_dir/vendor"
run_fails "Paquet incomplet refusé" \
  bash "$assemble" --source "$source_dir" --output-dir "$work_dir/assemble-broken" --tag v0.2.0-rc.1

# ---------------------------------------------------------------------------
# 8. Référence de la candidate dans les notes de release
# ---------------------------------------------------------------------------

stable_candidate="$script_dir/deploy/stable-candidate.sh"
notes_repo="$work_dir/notes"
notes_file="$work_dir/notes.md"

repo_init "$notes_repo"
(
  cd "$notes_repo"
  printf 'v1\n' > file.txt
  git add file.txt
  git commit --quiet -m "feat: version candidate"
  git tag -a v0.2.0-rc.1 -m v0.2.0-rc.1
  git switch --quiet -c main
  git commit --quiet --allow-empty -m "chore: fusion"
  git tag -a v0.2.0 -m v0.2.0
)

printf '# Release v0.2.0\n' > "$notes_file"
run_in_repo "$notes_repo" bash "$stable_candidate" --tag v0.2.0 --notes "$notes_file"
assert_contains "$notes_file" "Staging-Candidate: v0.2.0-rc.1" "Candidate staging référencée"

printf '# Release v0.2.0\n' > "$notes_file"
run_in_repo "$notes_repo" bash "$stable_candidate" --tag v0.2.0-rc.1 --notes "$notes_file"
assert_not_contains "$notes_file" "Staging-Candidate:" "Aucune section pour une candidate"

notes_repo="$work_dir/notes-divergent"
repo_init "$notes_repo"
(
  cd "$notes_repo"
  printf 'v1\n' > file.txt
  git add file.txt
  git commit --quiet -m "feat: version candidate"
  git tag -a v0.2.0-rc.1 -m v0.2.0-rc.1
  git switch --quiet -c main
  printf 'v2\n' >> file.txt
  git add file.txt
  git commit --quiet -m "fix: contenu différent"
  git tag -a v0.2.0 -m v0.2.0
)

printf '# Release v0.2.0\n' > "$notes_file"
run_in_repo "$notes_repo" bash "$stable_candidate" --tag v0.2.0 --notes "$notes_file"
assert_not_contains "$notes_file" "Staging-Candidate:" "Arbre différent non référencé"
assert_contains "$notes_file" "sera refusé" "Arbre différent non référencé"

# ---------------------------------------------------------------------------
# 9. Invariants statiques des scripts
# ---------------------------------------------------------------------------

scripts_dir="$script_dir"
workflows_dir="$project_root/.github/workflows"

# CHAN-21 lot 2 et CHAN-36 : seuls les jobs sqlite et mariadb de tests.yml
# peuvent exécuter leurs commandes de migration respectives. Les scripts et
# workflows de déploiement restent soumis à l'interdiction, y compris pour les
# commandes chaînées.
migration_checker="$project_root/scripts/ci/check-workflow-migrations.php"

migration_hits="$(grep -rEli 'artisan[[:space:]]+migrate|artisan[[:space:]]+db:wipe|migrate:(fresh|refresh|reset|rollback)|db:wipe|migrate[[:space:]]+--force' \
  "$scripts_dir/lib" "$scripts_dir/deploy" "$scripts_dir/package" 2>/dev/null || true)"

if [ -n "$migration_hits" ]; then
  fail "Aucune migration automatique ne doit être déclenchée dans les scripts de déploiement ou de packaging : $migration_hits"
else
  pass
fi

for workflow in "$workflows_dir"/*.yml; do
  allowed_job=""
  if [ "$(basename "$workflow")" = "tests.yml" ]; then
    allowed_job="mariadb,sqlite"
  fi

  checker_args=("$migration_checker" "$workflow")
  if [ -n "$allowed_job" ]; then
    checker_args+=("$allowed_job")
  fi

  if php "${checker_args[@]}" >/dev/null 2>&1; then
    pass
  else
    fail "Migration non autorisée dans $(basename "$workflow")."
  fi
done

migration_fixtures="$work_dir/migration-workflows"
mkdir -p "$migration_fixtures"

write_migration_fixture() {
  local name="$1"
  local job="$2"
  local command="$3"

  cat > "$migration_fixtures/$name.yml" <<YAML
jobs:
  $job:
    steps:
      - run: '$command'
YAML
}

write_migration_block_fixture() {
  local name="$1"
  local job="$2"
  local command="$3"

  {
    printf 'jobs:\n'
    printf '  %s:\n' "$job"
    printf '    steps:\n'
    printf '      - run: |\n'
    printf '%s\n' "$command" | sed 's/^/          /'
  } > "$migration_fixtures/$name.yml"
}

assert_migration_fixture_fails() {
  local name="$1"
  local allowed_job="${2-mariadb}"
  local description="$3"
  local checker_args=("$migration_checker" "$migration_fixtures/$name.yml")

  if [ -n "$allowed_job" ]; then
    checker_args+=("$allowed_job")
  fi

  if php "${checker_args[@]}" >/dev/null 2>&1; then
    fail "Le contrôle des migrations devait refuser : ${description}."
  else
    pass
  fi
}

write_migration_fixture "db-wipe-ci" "ci" "php artisan db:wipe"
assert_migration_fixture_fails "db-wipe-ci" "mariadb" "db:wipe dans le job ci"

write_migration_fixture "fresh-package-linux" "package-linux" "php artisan migrate:fresh --force"
assert_migration_fixture_fails "fresh-package-linux" "mariadb" "migrate:fresh dans package-linux"

write_migration_fixture "refresh-mariadb" "mariadb" "php artisan migrate:refresh"
assert_migration_fixture_fails "refresh-mariadb" "mariadb" "migrate:refresh dans mariadb"

write_migration_fixture "reset-mariadb" "mariadb" "php artisan migrate:reset"
assert_migration_fixture_fails "reset-mariadb" "mariadb" "migrate:reset dans mariadb"

write_migration_fixture "rollback-mariadb" "mariadb" "php artisan migrate:rollback"
assert_migration_fixture_fails "rollback-mariadb" "mariadb" "migrate:rollback dans mariadb"

write_migration_fixture "artisan-migrate-ci" "ci" "php artisan migrate"
assert_migration_fixture_fails "artisan-migrate-ci" "mariadb" "artisan migrate dans le job ci"

write_migration_fixture "chained-mariadb" "mariadb" "php artisan migrate:fresh --force --no-interaction && php artisan migrate:reset"
assert_migration_fixture_fails "chained-mariadb" "mariadb" "commande autorisée suivie d'une commande interdite"

write_migration_fixture "other-workflow" "deploy" "php artisan migrate --force"
assert_migration_fixture_fails "other-workflow" "" "migration dans un autre workflow"

write_migration_block_fixture "continuation-mariadb" "mariadb" "php artisan \\
  migrate:refresh"
assert_migration_fixture_fails "continuation-mariadb" "mariadb" "commande reconstituée sur plusieurs lignes"

write_migration_block_fixture "double-quoted-mariadb" "mariadb" 'php artisan "migrate:refresh"'
assert_migration_fixture_fails "double-quoted-mariadb" "mariadb" "argument entre guillemets doubles"

write_migration_block_fixture "single-quoted-mariadb" "mariadb" "php artisan 'migrate:refresh'"
assert_migration_fixture_fails "single-quoted-mariadb" "mariadb" "argument entre guillemets simples"

write_migration_block_fixture "env-prefix-mariadb" "mariadb" "APP_ENV=testing php artisan migrate:refresh"
assert_migration_fixture_fails "env-prefix-mariadb" "mariadb" "affectation d'environnement avant la commande"

write_migration_block_fixture "continuation-chain-mariadb" "mariadb" "php artisan migrate:fresh --force --no-interaction && \\
  php artisan migrate:reset"
assert_migration_fixture_fails "continuation-chain-mariadb" "mariadb" "chaîne avec continuation de ligne"

write_migration_block_fixture "pipe-mariadb" "mariadb" "php artisan migrate:fresh --force --no-interaction | tee /tmp/migrate.log"
assert_migration_fixture_fails "pipe-mariadb" "mariadb" "commande autorisée suivie d'un pipe"

write_migration_block_fixture "semicolon-mariadb" "mariadb" "php artisan migrate:fresh --force --no-interaction; echo ok"
assert_migration_fixture_fails "semicolon-mariadb" "mariadb" "commande autorisée suivie d'un point-virgule"

write_migration_block_fixture "or-mariadb" "mariadb" "true || php artisan migrate:refresh"
assert_migration_fixture_fails "or-mariadb" "mariadb" "commande interdite après un ou logique"

cat > "$migration_fixtures/allowed-mariadb.yml" <<'YAML'
jobs:
  mariadb:
    steps:
      - run: 'php artisan migrate:fresh --force --no-interaction'
      - run: 'php artisan migrate:status --no-ansi'
      - run: 'php scripts/ci/verify-mariadb-migrations.php'
YAML

if php "$migration_checker" "$migration_fixtures/allowed-mariadb.yml" mariadb >/dev/null 2>&1; then
  pass
else
  fail "Les trois commandes autorisées dans le job mariadb doivent être acceptées."
fi

cat > "$migration_fixtures/allowed-sqlite.yml" <<'YAML'
jobs:
  sqlite:
    steps:
      - run: 'php artisan migrate --force --no-interaction'
      - run: 'php artisan migrate:status --no-ansi'
      - run: 'php scripts/ci/verify-sqlite-migrations.php'
YAML

if php "$migration_checker" "$migration_fixtures/allowed-sqlite.yml" mariadb,sqlite >/dev/null 2>&1; then
  pass
else
  fail "Les trois commandes autorisées dans le job sqlite doivent être acceptées."
fi

if php "$migration_checker" "$migration_fixtures/allowed-sqlite.yml" mariadb >/dev/null 2>&1; then
  fail "Les commandes SQLite ne doivent pas être autorisées dans le job mariadb."
else
  pass
fi

if grep -rEl 'artisan[[:space:]]+down|maintenance:activate' \
  "$scripts_dir/lib" "$scripts_dir/deploy" "$scripts_dir/package" "$workflows_dir" >/dev/null 2>&1; then
  fail "Le mode maintenance ne doit pas être activé automatiquement."
else
  pass
fi

if grep -rEq '(^|[[:space:]])sudo([[:space:]]|$)' \
  "$scripts_dir/deploy/remote-deploy.sh" "$scripts_dir/deploy/remote-check.sh"; then
  fail "Les scripts serveur ne doivent pas utiliser sudo."
else
  pass
fi

# Politique .env 600 : la configuration doit être compilée par le déploiement
# et aucun code applicatif ne doit lire env() à l'exécution.
if grep -Fq 'artisan config:cache' "$scripts_dir/deploy/remote-deploy.sh"; then
  pass
else
  fail "Le déploiement doit compiler la configuration avant activation."
fi

env_calls="$(
  grep -rEl '\benv\(' \
    "$project_root/app" "$project_root/bootstrap" "$project_root/routes" \
    "$project_root/database" 2>/dev/null || true
)"

if [[ -z "$env_calls" ]]; then
  pass
else
  fail "Aucun appel env() ne doit subsister hors de config/ : $env_calls"
fi

if grep -rEq 'echo[[:space:]]+"?\$\{?SSH_PRIVATE_KEY|set[[:space:]]+-x' "$workflows_dir"; then
  fail "Aucun secret SSH ne doit être affiché dans les journaux."
else
  pass
fi

if grep -rEq 'cat[[:space:]]+[^|]*\.env' "$scripts_dir/deploy" "$workflows_dir"; then
  fail "Aucun fichier .env ne doit être affiché."
else
  pass
fi

if grep -Fq 'chantier.c2me.fr' "$workflows_dir/deploy-staging.yml"; then
  fail "Le workflow de staging ne doit pas référencer la production."
else
  pass
fi

if grep -Fq 'StrictHostKeyChecking=yes' "$workflows_dir/deploy-production.yml" \
  && ! grep -Fq 'SSH_PRIVATE_KEY' "$workflows_dir/deploy-staging.yml"; then
  pass
else
  fail "La production doit conserver la vérification SSH stricte et le staging ne doit plus exposer de clé SSH à GitHub."
fi

# ---------------------------------------------------------------------------
# Résultat
# ---------------------------------------------------------------------------

printf '%d assertions réussies, %d échec(s).\n' "$passed" "$failed"

if [[ "$failed" -ne 0 ]]; then
  exit 1
fi
