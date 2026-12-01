#!/usr/bin/env bash
#
# Résout et vérifie la promotion d'une release candidate vers la production.
#
# Le paquet de production n'est jamais reconstruit : il est téléchargé depuis
# l'exécution du workflow de staging qui l'a publié. Toutes les informations
# sont revérifiées avant le téléchargement et après.

set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
project_root="$(cd "$script_dir/../../.." && pwd)"
manifest_tool="$project_root/.github/scripts/lib/manifest.php"
github_data_tool="$project_root/.github/scripts/lib/github-data.php"
# shellcheck source=../lib/versions.sh
source "$script_dir/../lib/versions.sh"

max_pages=20
page_size=100

usage() {
  cat <<'USAGE'
Usage (variables d'environnement) :
  RELEASE_TAG         tag stable publié
  CANDIDATE_TAG       release candidate référencée par la release
  GITHUB_REPOSITORY   dépôt propriétaire/nom
  WORK_DIR            répertoire de travail (facultatif)
  STAGING_WORKFLOW    fichier du workflow de staging (facultatif)

Vérifie la correspondance candidate/stable, retrouve l'exécution de staging,
télécharge l'artefact temporaire GitHub, vérifie le paquet et le manifeste dans OVH, puis contrôle leur intégrité.
USAGE
}

fail() {
  printf 'ERREUR: %s\n' "$*" >&2
  exit 1
}

emit() {
  local key="$1"
  local value="$2"

  printf '%s=%s\n' "$key" "$value"

  if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
    printf '%s=%s\n' "$key" "$value" >> "$GITHUB_OUTPUT"
  fi
}

manifest_get() {
  php "$manifest_tool" get "$1" "$2"
}

require_manifest_value() {
  local file="$1"
  local key="$2"
  local expected="$3"

  local actual
  actual="$(manifest_get "$file" "$key" 2>/dev/null || true)"

  if [[ "$actual" != "$expected" ]]; then
    fail "manifeste incohérent pour $key : attendu '$expected', obtenu '$actual'"
  fi
}

count_lines() {
  local file="$1"

  printf '%s\n' "$(grep -c . "$file" 2>/dev/null || true)"
}

# Récupère toutes les pages d'exécutions correspondant au commit de la
# candidate. La pagination est bornée : au-delà, la résolution échoue plutôt
# que de sélectionner une exécution au hasard.
fetch_all_runs() {
  local endpoint="$1"
  local output="$2"
  local page=1
  local file
  local count

  : > "$output"

  while (( page <= max_pages )); do
    file="$work_dir/runs-page-${page}.json"
    gh api "${endpoint}&per_page=${page_size}&page=${page}" > "$file"
    php "$github_data_tool" runs "$file" "$candidate_tag" >> "$output"
    count="$(php "$github_data_tool" count "$file" workflow_runs)"

    if (( count < page_size )); then
      return 0
    fi

    page=$((page + 1))
  done

  fail "pagination des exécutions dépassée pour $candidate_tag"
}

# Récupère toutes les pages d'artefacts portant le nom demandé.
fetch_all_artifacts() {
  local endpoint="$1"
  local name="$2"
  local output="$3"
  local page=1
  local file
  local count

  : > "$output"

  while (( page <= max_pages )); do
    file="$work_dir/artifacts-${page}.json"
    gh api "${endpoint}&per_page=${page_size}&page=${page}" > "$file"
    php "$github_data_tool" artifacts "$file" "$name" >> "$output"
    count="$(php "$github_data_tool" count "$file" artifacts)"

    if (( count < page_size )); then
      return 0
    fi

    page=$((page + 1))
  done

  fail "pagination des artefacts dépassée pour $name"
}

release_tag="${RELEASE_TAG:-}"
candidate_tag="${CANDIDATE_TAG:-}"
repository="${GITHUB_REPOSITORY:-}"
work_dir="${WORK_DIR:-${RUNNER_TEMP:-/tmp}/promotion}"
staging_workflow="${STAGING_WORKFLOW:-deploy-staging.yml}"

if [[ -z "$release_tag" || -z "$candidate_tag" || -z "$repository" ]]; then
  usage >&2
  exit 64
fi

if [[ "${1:-}" == "-h" || "${1:-}" == "--help" ]]; then
  usage
  exit 0
fi

version_is_stable "$release_tag" || fail "tag stable invalide : $release_tag"
version_is_rc "$candidate_tag" || fail "tag de release candidate invalide : $candidate_tag"

if [[ "$(version_base "$candidate_tag")" != "$release_tag" ]]; then
  fail "la candidate $candidate_tag ne correspond pas à la version stable $release_tag"
fi

for tag in "$release_tag" "$candidate_tag"; do
  if [[ "$(git cat-file -t "refs/tags/${tag}" 2>/dev/null || true)" != "tag" ]]; then
    fail "le tag $tag doit exister et être annoté"
  fi
done

candidate_commit="$(git rev-parse "${candidate_tag}^{commit}")"
candidate_tree="$(git rev-parse "${candidate_tag}^{tree}")"
release_commit="$(git rev-parse "${release_tag}^{commit}")"
release_tree="$(git rev-parse "${release_tag}^{tree}")"

if ! git rev-parse -q --verify "origin/develop^{commit}" >/dev/null; then
  fail "référence origin/develop introuvable : historique incomplet"
fi

if ! git merge-base --is-ancestor "$candidate_commit" "origin/develop^{commit}"; then
  fail "la candidate $candidate_tag n'appartient pas à l'historique de origin/develop"
fi

if [[ "$candidate_tree" != "$release_tree" ]]; then
  fail "les arbres Git diffèrent entre $candidate_tag ($candidate_tree) et $release_tag ($release_tree)"
fi

rm -rf "$work_dir"
mkdir -p "$work_dir"

runs_list="$work_dir/staging-runs.txt"
fetch_all_runs "repos/${repository}/actions/runs?head_sha=${candidate_commit}" "$runs_list"

if [[ ! -s "$runs_list" ]]; then
  fail "aucune exécution du workflow de staging trouvée pour le tag $candidate_tag"
fi

first_run="$(head -n 1 "$runs_list")"
IFS=
if [[ ! "$staging_run_id" =~ ^[0-9]+$ || ! "$staging_run_attempt" =~ ^[1-9][0-9]*$ ]]; then
  fail "identifiant ou tentative d'exécution de staging invalide."
fi

if [[ "$run_status" != "completed" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) n'est pas terminée : $run_status"
fi

if [[ "$run_conclusion" != "success" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) a échoué : ${run_conclusion:-inconnu}"
fi

if [[ "$run_head_sha" != "$candidate_commit" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur $run_head_sha et non $candidate_commit"
fi

if [[ "$run_head_branch" != "$candidate_tag" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur le tag $run_head_branch et non $candidate_tag"
fi

if [[ "$run_event" != "push" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id n'a pas été déclenchée par un push ($run_event)"
fi

if [[ "$run_path" != ".github/workflows/${staging_workflow}" ]]; then
  fail "provenance incohérente : workflow inattendu pour l'exécution $staging_run_id ($run_path)"
fi

package_name="chantier-package-${candidate_tag}"
manifest_name="chantier-manifest-${candidate_tag}"

package_lines="$work_dir/package-artifacts.txt"
manifest_lines="$work_dir/manifest-artifacts.txt"
artifacts_endpoint="repos/${repository}/actions/runs/${staging_run_id}/artifacts?"

fetch_all_artifacts "$artifacts_endpoint" "$package_name" "$package_lines"
fetch_all_artifacts "$artifacts_endpoint" "$manifest_name" "$manifest_lines"

package_count="$(count_lines "$package_lines")"
manifest_count="$(count_lines "$manifest_lines")"

if [[ "$package_count" -eq 0 ]]; then
  fail "artefact de paquet introuvable pour $candidate_tag"
fi

if [[ "$package_count" -gt 1 ]]; then
  fail "plusieurs artefacts de paquet portent le nom $package_name : ambiguïté refusée"
fi

if [[ "$manifest_count" -eq 0 ]]; then
  fail "artefact de manifeste introuvable pour $candidate_tag"
fi

if [[ "$manifest_count" -gt 1 ]]; then
  fail "plusieurs artefacts de manifeste portent le nom $manifest_name : ambiguïté refusée"
fi

IFS=$'\t' read -r package_artifact_id package_expired _package_name _package_size <<< "$(head -n 1 "$package_lines")"
IFS=$'\t' read -r manifest_artifact_id manifest_expired _manifest_name _manifest_size <<< "$(head -n 1 "$manifest_lines")"

if [[ "$package_expired" != "false" ]]; then
  fail "artefact de paquet expiré pour $candidate_tag : déploiement refusé"
fi

if [[ "$manifest_expired" != "false" ]]; then
  fail "artefact de manifeste expiré pour $candidate_tag : déploiement refusé"
fi

package_dir="$work_dir/package"
manifest_dir="$work_dir/manifest"

gh run download "$staging_run_id" --repo "$repository" --name "$package_name" --dir "$package_dir"
gh run download "$staging_run_id" --repo "$repository" --name "$manifest_name" --dir "$manifest_dir"

package_file="$package_dir/chantier-${candidate_tag}.tar.gz"
manifest_file="$manifest_dir/manifest.json"

[[ -f "$package_file" ]] || fail "paquet téléchargé introuvable : $package_file"
[[ -f "$manifest_file" ]] || fail "manifeste téléchargé introuvable : $manifest_file"

computed_sha="$(sha256sum "$package_file" | awk '{print $1}')"

[[ "$computed_sha" =~ ^[0-9a-f]{64}$ ]] || fail "empreinte SHA-256 invalide pour le paquet téléchargé"

if [[ -f "$package_dir/chantier-${candidate_tag}.tar.gz.sha256" ]]; then
  published_sha="$(awk '{print $1}' "$package_dir/chantier-${candidate_tag}.tar.gz.sha256")"

  if [[ "$published_sha" != "$computed_sha" ]]; then
    fail "le paquet téléchargé ne correspond pas à son empreinte publiée"
  fi
fi

php "$manifest_tool" validate "$manifest_file" >/dev/null

require_manifest_value "$manifest_file" environment staging
require_manifest_value "$manifest_file" version "$candidate_tag"
require_manifest_value "$manifest_file" tag "$candidate_tag"
require_manifest_value "$manifest_file" commit_sha "$candidate_commit"
require_manifest_value "$manifest_file" tree_sha "$candidate_tree"
require_manifest_value "$manifest_file" workflow.run_id "$staging_run_id"
require_manifest_value "$manifest_file" workflow.run_attempt "$staging_run_attempt"
require_manifest_value "$manifest_file" workflow.name "deploy-staging"
require_manifest_value "$manifest_file" github_artifact.id "$package_artifact_id"
require_manifest_value "$manifest_file" github_artifact.name "$package_name"
require_manifest_value "$manifest_file" github_artifact.run_id "$staging_run_id"
require_manifest_value "$manifest_file" github_artifact.run_attempt "$staging_run_attempt"
require_manifest_value "$manifest_file" package.sha256 "$computed_sha"
require_manifest_value "$manifest_file" deployment.status success
require_manifest_value "$manifest_file" deployment.run_id "$staging_run_id"
require_manifest_value "$manifest_file" deployment.run_attempt "$staging_run_attempt"

ovh_endpoint="\${OVH_S3_ENDPOINT:-}"
ovh_bucket="\${OVH_S3_BUCKET:-}"
ovh_region="\${OVH_S3_REGION:-}"
for name in OVH_S3_ENDPOINT OVH_S3_BUCKET OVH_S3_REGION AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; do
  [[ -n "\${!name:-}" ]] || fail "Configuration OVH/AWS absente : $name"
done
[[ "$ovh_endpoint" == "https://s3.eu-west-par.io.cloud.ovh.net" ]] || fail "Endpoint OVH inattendu."
[[ "$ovh_bucket" == "c2me-chantier-deployments" ]] || fail "Bucket OVH inattendu."
[[ "$ovh_region" == "eu-west-par" ]] || fail "Région OVH inattendue."
command -v aws >/dev/null 2>&1 || fail "AWS CLI absent du runner."

package_key="$(manifest_get "$manifest_file" storage.package_key)"
package_version_id="$(manifest_get "$manifest_file" storage.package_version_id)"
checksum_key="$(manifest_get "$manifest_file" storage.checksum_key)"
staging_manifest_key="$(manifest_get "$manifest_file" storage.manifest_key)"
expected_size="$(manifest_get "$manifest_file" package.size_bytes)"

require_manifest_value "$manifest_file" storage.endpoint "$ovh_endpoint"
require_manifest_value "$manifest_file" storage.bucket "$ovh_bucket"
require_manifest_value "$manifest_file" storage.region "$ovh_region"
require_manifest_value "$manifest_file" package.filename package.tar.gz
require_manifest_value "$manifest_file" package.checksum_filename package.tar.gz.sha256

ovh_package="$work_dir/ovh-package.tar.gz"
ovh_package_response="$(aws s3api get-object \
  --endpoint-url "$ovh_endpoint" --region "$ovh_region" \
  --bucket "$ovh_bucket" --key "$package_key" \
  --version-id "$package_version_id" --no-cli-pager "$ovh_package")" \
  || fail "Impossible de télécharger la version OVH du paquet."

ovh_package_version="$(printf '%s' "$ovh_package_response" | php -r '
  $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
  echo is_string($data["VersionId"] ?? null) ? $data["VersionId"] : "";
')"
[[ "$ovh_package_version" == "$package_version_id" ]] || fail "VersionId du paquet OVH incohérent."

ovh_sha="$(sha256sum "$ovh_package" | awk '{print $1}')"
ovh_size="$(wc -c < "$ovh_package" | tr -d '[:space:]')"
[[ "$ovh_sha" == "$computed_sha" ]] || fail "Le paquet OVH ne correspond pas au paquet GitHub temporaire."
[[ "$ovh_size" == "$expected_size" ]] || fail "Taille du paquet OVH incohérente avec le manifeste."
cmp -s "$package_file" "$ovh_package" || fail "Le paquet GitHub et la version OVH ne sont pas strictement identiques."

ovh_checksum="$work_dir/ovh-package-checksum.txt"
aws s3api get-object \
  --endpoint-url "$ovh_endpoint" --region "$ovh_region" \
  --bucket "$ovh_bucket" --key "$checksum_key" --no-cli-pager "$ovh_checksum" >/dev/null \
  || fail "Checksum OVH introuvable."
[[ "$(awk 'NR == 1 {print $1}' "$ovh_checksum")" == "$computed_sha" ]] || fail "Checksum OVH incohérent."

staging_manifest_copy="$work_dir/ovh-staging-manifest.json"
ovh_manifest_response="$(aws s3api get-object \
  --endpoint-url "$ovh_endpoint" --region "$ovh_region" \
  --bucket "$ovh_bucket" --key "$staging_manifest_key" \
  --no-cli-pager "$staging_manifest_copy")" \
  || fail "Manifeste staging absent d'OVH."
staging_manifest_version_id="$(printf '%s' "$ovh_manifest_response" | php -r '
  $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
  $value = $data["VersionId"] ?? "";
  if (! is_string($value) || $value === "" || $value === "null") {
      exit(1);
  }
  echo $value;
')" || fail "VersionId du manifeste staging absent."
cmp -s "$manifest_file" "$staging_manifest_copy" || fail "Le manifeste staging OVH diffère du manifeste validé depuis GitHub."

package_size_bytes="$expected_size"
package_workflow_run_id="$(manifest_get "$manifest_file" package.workflow_run_id)"
package_workflow_run_attempt="$(manifest_get "$manifest_file" package.workflow_run_attempt)"
package_commit_sha="$(manifest_get "$manifest_file" package.commit_sha)"
package_tree_sha="$(manifest_get "$manifest_file" package.tree_sha)"

emit release_tag "$release_tag"
emit release_commit "$release_commit"
emit release_tree "$release_tree"
emit candidate_tag "$candidate_tag"
emit candidate_commit "$candidate_commit"
emit candidate_tree "$candidate_tree"
emit staging_run_id "$staging_run_id"
emit staging_run_attempt "$staging_run_attempt"
emit package_artifact_id "$package_artifact_id"
emit package_key "$package_key"
emit package_version_id "$package_version_id"
emit checksum_key "$checksum_key"
emit staging_manifest_key "$staging_manifest_key"
emit staging_manifest_version_id "$staging_manifest_version_id"
emit package_size_bytes "$package_size_bytes"
emit package_commit_sha "$package_commit_sha"
emit package_tree_sha "$package_tree_sha"
emit package_workflow_run_id "$package_workflow_run_id"
emit package_workflow_run_attempt "$package_workflow_run_attempt"
emit manifest_artifact_id "$manifest_artifact_id"
emit package_name "$package_name"
emit manifest_name "$manifest_name"
emit package_path "$package_file"
emit manifest_path "$manifest_file"
emit sha256 "$computed_sha"
\t' read -r staging_run_id run_status run_conclusion run_head_sha run_head_branch run_event run_path staging_run_attempt _run_created_at <<< "$first_run"

if [[ ! "$staging_run_id" =~ ^[0-9]+$ ]]; then
  fail "identifiant d'exécution de staging invalide : ${staging_run_id:-vide}"
fi

if [[ "$run_status" != "completed" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) n'est pas terminée : $run_status"
fi

if [[ "$run_conclusion" != "success" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) a échoué : ${run_conclusion:-inconnu}"
fi

if [[ "$run_head_sha" != "$candidate_commit" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur $run_head_sha et non $candidate_commit"
fi

if [[ "$run_head_branch" != "$candidate_tag" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur le tag $run_head_branch et non $candidate_tag"
fi

if [[ "$run_event" != "push" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id n'a pas été déclenchée par un push ($run_event)"
fi

if [[ "$run_path" != ".github/workflows/${staging_workflow}" ]]; then
  fail "provenance incohérente : workflow inattendu pour l'exécution $staging_run_id ($run_path)"
fi

package_name="chantier-package-${candidate_tag}"
manifest_name="chantier-manifest-${candidate_tag}"

package_lines="$work_dir/package-artifacts.txt"
manifest_lines="$work_dir/manifest-artifacts.txt"
artifacts_endpoint="repos/${repository}/actions/runs/${staging_run_id}/artifacts?"

fetch_all_artifacts "$artifacts_endpoint" "$package_name" "$package_lines"
fetch_all_artifacts "$artifacts_endpoint" "$manifest_name" "$manifest_lines"

package_count="$(count_lines "$package_lines")"
manifest_count="$(count_lines "$manifest_lines")"

if [[ "$package_count" -eq 0 ]]; then
  fail "artefact de paquet introuvable pour $candidate_tag"
fi

if [[ "$package_count" -gt 1 ]]; then
  fail "plusieurs artefacts de paquet portent le nom $package_name : ambiguïté refusée"
fi

if [[ "$manifest_count" -eq 0 ]]; then
  fail "artefact de manifeste introuvable pour $candidate_tag"
fi

if [[ "$manifest_count" -gt 1 ]]; then
  fail "plusieurs artefacts de manifeste portent le nom $manifest_name : ambiguïté refusée"
fi

IFS=$'\t' read -r package_artifact_id package_expired _package_name _package_size <<< "$(head -n 1 "$package_lines")"
IFS=$'\t' read -r manifest_artifact_id manifest_expired _manifest_name _manifest_size <<< "$(head -n 1 "$manifest_lines")"

if [[ "$package_expired" != "false" ]]; then
  fail "artefact de paquet expiré pour $candidate_tag : déploiement refusé"
fi

if [[ "$manifest_expired" != "false" ]]; then
  fail "artefact de manifeste expiré pour $candidate_tag : déploiement refusé"
fi

package_dir="$work_dir/package"
manifest_dir="$work_dir/manifest"

gh run download "$staging_run_id" --repo "$repository" --name "$package_name" --dir "$package_dir"
gh run download "$staging_run_id" --repo "$repository" --name "$manifest_name" --dir "$manifest_dir"

package_file="$package_dir/chantier-${candidate_tag}.tar.gz"
manifest_file="$manifest_dir/manifest.json"

[[ -f "$package_file" ]] || fail "paquet téléchargé introuvable : $package_file"
[[ -f "$manifest_file" ]] || fail "manifeste téléchargé introuvable : $manifest_file"

computed_sha="$(sha256sum "$package_file" | awk '{print $1}')"

[[ "$computed_sha" =~ ^[0-9a-f]{64}$ ]] || fail "empreinte SHA-256 invalide pour le paquet téléchargé"

if [[ -f "$package_dir/chantier-${candidate_tag}.tar.gz.sha256" ]]; then
  published_sha="$(awk '{print $1}' "$package_dir/chantier-${candidate_tag}.tar.gz.sha256")"

  if [[ "$published_sha" != "$computed_sha" ]]; then
    fail "le paquet téléchargé ne correspond pas à son empreinte publiée"
  fi
fi

php "$manifest_tool" validate "$manifest_file" >/dev/null

require_manifest_value "$manifest_file" environment staging
require_manifest_value "$manifest_file" version "$candidate_tag"
require_manifest_value "$manifest_file" tag "$candidate_tag"
require_manifest_value "$manifest_file" commit_sha "$candidate_commit"
require_manifest_value "$manifest_file" tree_sha "$candidate_tree"
require_manifest_value "$manifest_file" workflow.run_id "$staging_run_id"
require_manifest_value "$manifest_file" workflow.name "deploy-staging"
require_manifest_value "$manifest_file" github_artifact.id "$package_artifact_id"
require_manifest_value "$manifest_file" github_artifact.name "$package_name"
require_manifest_value "$manifest_file" package.sha256 "$computed_sha"
require_manifest_value "$manifest_file" deployment.status success
require_manifest_value "$manifest_file" deployment.run_id "$staging_run_id"

emit release_tag "$release_tag"
emit release_commit "$release_commit"
emit release_tree "$release_tree"
emit candidate_tag "$candidate_tag"
emit candidate_commit "$candidate_commit"
emit candidate_tree "$candidate_tree"
emit staging_run_id "$staging_run_id"
emit package_artifact_id "$package_artifact_id"
emit package_key "$(manifest_get "$manifest_file" storage.package_key)"
emit package_version_id "$(manifest_get "$manifest_file" storage.package_version_id)"
emit manifest_artifact_id "$manifest_artifact_id"
emit package_name "$package_name"
emit manifest_name "$manifest_name"
emit package_path "$package_file"
emit manifest_path "$manifest_file"
emit sha256 "$computed_sha"
\t' read -r staging_run_id run_status run_conclusion run_head_sha run_head_branch run_event run_path staging_run_attempt _run_created_at <<< "$first_run"

if [[ ! "$staging_run_id" =~ ^[0-9]+$ || ! "$staging_run_attempt" =~ ^[1-9][0-9]*$ ]]; then
  fail "identifiant ou tentative d'exécution de staging invalide."
fi

if [[ "$run_status" != "completed" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) n'est pas terminée : $run_status"
fi

if [[ "$run_conclusion" != "success" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) a échoué : ${run_conclusion:-inconnu}"
fi

if [[ "$run_head_sha" != "$candidate_commit" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur $run_head_sha et non $candidate_commit"
fi

if [[ "$run_head_branch" != "$candidate_tag" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur le tag $run_head_branch et non $candidate_tag"
fi

if [[ "$run_event" != "push" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id n'a pas été déclenchée par un push ($run_event)"
fi

if [[ "$run_path" != ".github/workflows/${staging_workflow}" ]]; then
  fail "provenance incohérente : workflow inattendu pour l'exécution $staging_run_id ($run_path)"
fi

package_name="chantier-package-${candidate_tag}"
manifest_name="chantier-manifest-${candidate_tag}"

package_lines="$work_dir/package-artifacts.txt"
manifest_lines="$work_dir/manifest-artifacts.txt"
artifacts_endpoint="repos/${repository}/actions/runs/${staging_run_id}/artifacts?"

fetch_all_artifacts "$artifacts_endpoint" "$package_name" "$package_lines"
fetch_all_artifacts "$artifacts_endpoint" "$manifest_name" "$manifest_lines"

package_count="$(count_lines "$package_lines")"
manifest_count="$(count_lines "$manifest_lines")"

if [[ "$package_count" -eq 0 ]]; then
  fail "artefact de paquet introuvable pour $candidate_tag"
fi

if [[ "$package_count" -gt 1 ]]; then
  fail "plusieurs artefacts de paquet portent le nom $package_name : ambiguïté refusée"
fi

if [[ "$manifest_count" -eq 0 ]]; then
  fail "artefact de manifeste introuvable pour $candidate_tag"
fi

if [[ "$manifest_count" -gt 1 ]]; then
  fail "plusieurs artefacts de manifeste portent le nom $manifest_name : ambiguïté refusée"
fi

IFS=$'\t' read -r package_artifact_id package_expired _package_name _package_size <<< "$(head -n 1 "$package_lines")"
IFS=$'\t' read -r manifest_artifact_id manifest_expired _manifest_name _manifest_size <<< "$(head -n 1 "$manifest_lines")"

if [[ "$package_expired" != "false" ]]; then
  fail "artefact de paquet expiré pour $candidate_tag : déploiement refusé"
fi

if [[ "$manifest_expired" != "false" ]]; then
  fail "artefact de manifeste expiré pour $candidate_tag : déploiement refusé"
fi

package_dir="$work_dir/package"
manifest_dir="$work_dir/manifest"

gh run download "$staging_run_id" --repo "$repository" --name "$package_name" --dir "$package_dir"
gh run download "$staging_run_id" --repo "$repository" --name "$manifest_name" --dir "$manifest_dir"

package_file="$package_dir/chantier-${candidate_tag}.tar.gz"
manifest_file="$manifest_dir/manifest.json"

[[ -f "$package_file" ]] || fail "paquet téléchargé introuvable : $package_file"
[[ -f "$manifest_file" ]] || fail "manifeste téléchargé introuvable : $manifest_file"

computed_sha="$(sha256sum "$package_file" | awk '{print $1}')"

[[ "$computed_sha" =~ ^[0-9a-f]{64}$ ]] || fail "empreinte SHA-256 invalide pour le paquet téléchargé"

if [[ -f "$package_dir/chantier-${candidate_tag}.tar.gz.sha256" ]]; then
  published_sha="$(awk '{print $1}' "$package_dir/chantier-${candidate_tag}.tar.gz.sha256")"

  if [[ "$published_sha" != "$computed_sha" ]]; then
    fail "le paquet téléchargé ne correspond pas à son empreinte publiée"
  fi
fi

php "$manifest_tool" validate "$manifest_file" >/dev/null

require_manifest_value "$manifest_file" environment staging
require_manifest_value "$manifest_file" version "$candidate_tag"
require_manifest_value "$manifest_file" tag "$candidate_tag"
require_manifest_value "$manifest_file" commit_sha "$candidate_commit"
require_manifest_value "$manifest_file" tree_sha "$candidate_tree"
require_manifest_value "$manifest_file" workflow.run_id "$staging_run_id"
require_manifest_value "$manifest_file" workflow.run_attempt "$staging_run_attempt"
require_manifest_value "$manifest_file" workflow.name "deploy-staging"
require_manifest_value "$manifest_file" github_artifact.id "$package_artifact_id"
require_manifest_value "$manifest_file" github_artifact.name "$package_name"
require_manifest_value "$manifest_file" github_artifact.run_id "$staging_run_id"
require_manifest_value "$manifest_file" github_artifact.run_attempt "$staging_run_attempt"
require_manifest_value "$manifest_file" package.sha256 "$computed_sha"
require_manifest_value "$manifest_file" deployment.status success
require_manifest_value "$manifest_file" deployment.run_id "$staging_run_id"
require_manifest_value "$manifest_file" deployment.run_attempt "$staging_run_attempt"

ovh_endpoint="\${OVH_S3_ENDPOINT:-}"
ovh_bucket="\${OVH_S3_BUCKET:-}"
ovh_region="\${OVH_S3_REGION:-}"
for name in OVH_S3_ENDPOINT OVH_S3_BUCKET OVH_S3_REGION AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; do
  [[ -n "\${!name:-}" ]] || fail "Configuration OVH/AWS absente : $name"
done
[[ "$ovh_endpoint" == "https://s3.eu-west-par.io.cloud.ovh.net" ]] || fail "Endpoint OVH inattendu."
[[ "$ovh_bucket" == "c2me-chantier-deployments" ]] || fail "Bucket OVH inattendu."
[[ "$ovh_region" == "eu-west-par" ]] || fail "Région OVH inattendue."
command -v aws >/dev/null 2>&1 || fail "AWS CLI absent du runner."

package_key="$(manifest_get "$manifest_file" storage.package_key)"
package_version_id="$(manifest_get "$manifest_file" storage.package_version_id)"
checksum_key="$(manifest_get "$manifest_file" storage.checksum_key)"
staging_manifest_key="$(manifest_get "$manifest_file" storage.manifest_key)"
expected_size="$(manifest_get "$manifest_file" package.size_bytes)"

require_manifest_value "$manifest_file" storage.endpoint "$ovh_endpoint"
require_manifest_value "$manifest_file" storage.bucket "$ovh_bucket"
require_manifest_value "$manifest_file" storage.region "$ovh_region"
require_manifest_value "$manifest_file" package.filename package.tar.gz
require_manifest_value "$manifest_file" package.checksum_filename package.tar.gz.sha256

ovh_package="$work_dir/ovh-package.tar.gz"
ovh_package_response="$(aws s3api get-object \
  --endpoint-url "$ovh_endpoint" --region "$ovh_region" \
  --bucket "$ovh_bucket" --key "$package_key" \
  --version-id "$package_version_id" --no-cli-pager "$ovh_package")" \
  || fail "Impossible de télécharger la version OVH du paquet."

ovh_package_version="$(printf '%s' "$ovh_package_response" | php -r '
  $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
  echo is_string($data["VersionId"] ?? null) ? $data["VersionId"] : "";
')"
[[ "$ovh_package_version" == "$package_version_id" ]] || fail "VersionId du paquet OVH incohérent."

ovh_sha="$(sha256sum "$ovh_package" | awk '{print $1}')"
ovh_size="$(wc -c < "$ovh_package" | tr -d '[:space:]')"
[[ "$ovh_sha" == "$computed_sha" ]] || fail "Le paquet OVH ne correspond pas au paquet GitHub temporaire."
[[ "$ovh_size" == "$expected_size" ]] || fail "Taille du paquet OVH incohérente avec le manifeste."
cmp -s "$package_file" "$ovh_package" || fail "Le paquet GitHub et la version OVH ne sont pas strictement identiques."

ovh_checksum="$work_dir/ovh-package-checksum.txt"
aws s3api get-object \
  --endpoint-url "$ovh_endpoint" --region "$ovh_region" \
  --bucket "$ovh_bucket" --key "$checksum_key" --no-cli-pager "$ovh_checksum" >/dev/null \
  || fail "Checksum OVH introuvable."
[[ "$(awk 'NR == 1 {print $1}' "$ovh_checksum")" == "$computed_sha" ]] || fail "Checksum OVH incohérent."

staging_manifest_copy="$work_dir/ovh-staging-manifest.json"
ovh_manifest_response="$(aws s3api get-object \
  --endpoint-url "$ovh_endpoint" --region "$ovh_region" \
  --bucket "$ovh_bucket" --key "$staging_manifest_key" \
  --no-cli-pager "$staging_manifest_copy")" \
  || fail "Manifeste staging absent d'OVH."
staging_manifest_version_id="$(printf '%s' "$ovh_manifest_response" | php -r '
  $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
  $value = $data["VersionId"] ?? "";
  if (! is_string($value) || $value === "" || $value === "null") {
      exit(1);
  }
  echo $value;
')" || fail "VersionId du manifeste staging absent."
cmp -s "$manifest_file" "$staging_manifest_copy" || fail "Le manifeste staging OVH diffère du manifeste validé depuis GitHub."

package_size_bytes="$expected_size"
package_workflow_run_id="$(manifest_get "$manifest_file" package.workflow_run_id)"
package_workflow_run_attempt="$(manifest_get "$manifest_file" package.workflow_run_attempt)"
package_commit_sha="$(manifest_get "$manifest_file" package.commit_sha)"
package_tree_sha="$(manifest_get "$manifest_file" package.tree_sha)"

emit release_tag "$release_tag"
emit release_commit "$release_commit"
emit release_tree "$release_tree"
emit candidate_tag "$candidate_tag"
emit candidate_commit "$candidate_commit"
emit candidate_tree "$candidate_tree"
emit staging_run_id "$staging_run_id"
emit staging_run_attempt "$staging_run_attempt"
emit package_artifact_id "$package_artifact_id"
emit package_key "$package_key"
emit package_version_id "$package_version_id"
emit checksum_key "$checksum_key"
emit staging_manifest_key "$staging_manifest_key"
emit staging_manifest_version_id "$staging_manifest_version_id"
emit package_size_bytes "$package_size_bytes"
emit package_commit_sha "$package_commit_sha"
emit package_tree_sha "$package_tree_sha"
emit package_workflow_run_id "$package_workflow_run_id"
emit package_workflow_run_attempt "$package_workflow_run_attempt"
emit manifest_artifact_id "$manifest_artifact_id"
emit package_name "$package_name"
emit manifest_name "$manifest_name"
emit package_path "$package_file"
emit manifest_path "$manifest_file"
emit sha256 "$computed_sha"
\t' read -r staging_run_id run_status run_conclusion run_head_sha run_head_branch run_event run_path staging_run_attempt _run_created_at <<< "$first_run"

if [[ ! "$staging_run_id" =~ ^[0-9]+$ ]]; then
  fail "identifiant d'exécution de staging invalide : ${staging_run_id:-vide}"
fi

if [[ "$run_status" != "completed" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) n'est pas terminée : $run_status"
fi

if [[ "$run_conclusion" != "success" ]]; then
  fail "l'exécution de staging la plus récente ($staging_run_id) a échoué : ${run_conclusion:-inconnu}"
fi

if [[ "$run_head_sha" != "$candidate_commit" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur $run_head_sha et non $candidate_commit"
fi

if [[ "$run_head_branch" != "$candidate_tag" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id porte sur le tag $run_head_branch et non $candidate_tag"
fi

if [[ "$run_event" != "push" ]]; then
  fail "provenance incohérente : l'exécution $staging_run_id n'a pas été déclenchée par un push ($run_event)"
fi

if [[ "$run_path" != ".github/workflows/${staging_workflow}" ]]; then
  fail "provenance incohérente : workflow inattendu pour l'exécution $staging_run_id ($run_path)"
fi

package_name="chantier-package-${candidate_tag}"
manifest_name="chantier-manifest-${candidate_tag}"

package_lines="$work_dir/package-artifacts.txt"
manifest_lines="$work_dir/manifest-artifacts.txt"
artifacts_endpoint="repos/${repository}/actions/runs/${staging_run_id}/artifacts?"

fetch_all_artifacts "$artifacts_endpoint" "$package_name" "$package_lines"
fetch_all_artifacts "$artifacts_endpoint" "$manifest_name" "$manifest_lines"

package_count="$(count_lines "$package_lines")"
manifest_count="$(count_lines "$manifest_lines")"

if [[ "$package_count" -eq 0 ]]; then
  fail "artefact de paquet introuvable pour $candidate_tag"
fi

if [[ "$package_count" -gt 1 ]]; then
  fail "plusieurs artefacts de paquet portent le nom $package_name : ambiguïté refusée"
fi

if [[ "$manifest_count" -eq 0 ]]; then
  fail "artefact de manifeste introuvable pour $candidate_tag"
fi

if [[ "$manifest_count" -gt 1 ]]; then
  fail "plusieurs artefacts de manifeste portent le nom $manifest_name : ambiguïté refusée"
fi

IFS=$'\t' read -r package_artifact_id package_expired _package_name _package_size <<< "$(head -n 1 "$package_lines")"
IFS=$'\t' read -r manifest_artifact_id manifest_expired _manifest_name _manifest_size <<< "$(head -n 1 "$manifest_lines")"

if [[ "$package_expired" != "false" ]]; then
  fail "artefact de paquet expiré pour $candidate_tag : déploiement refusé"
fi

if [[ "$manifest_expired" != "false" ]]; then
  fail "artefact de manifeste expiré pour $candidate_tag : déploiement refusé"
fi

package_dir="$work_dir/package"
manifest_dir="$work_dir/manifest"

gh run download "$staging_run_id" --repo "$repository" --name "$package_name" --dir "$package_dir"
gh run download "$staging_run_id" --repo "$repository" --name "$manifest_name" --dir "$manifest_dir"

package_file="$package_dir/chantier-${candidate_tag}.tar.gz"
manifest_file="$manifest_dir/manifest.json"

[[ -f "$package_file" ]] || fail "paquet téléchargé introuvable : $package_file"
[[ -f "$manifest_file" ]] || fail "manifeste téléchargé introuvable : $manifest_file"

computed_sha="$(sha256sum "$package_file" | awk '{print $1}')"

[[ "$computed_sha" =~ ^[0-9a-f]{64}$ ]] || fail "empreinte SHA-256 invalide pour le paquet téléchargé"

if [[ -f "$package_dir/chantier-${candidate_tag}.tar.gz.sha256" ]]; then
  published_sha="$(awk '{print $1}' "$package_dir/chantier-${candidate_tag}.tar.gz.sha256")"

  if [[ "$published_sha" != "$computed_sha" ]]; then
    fail "le paquet téléchargé ne correspond pas à son empreinte publiée"
  fi
fi

php "$manifest_tool" validate "$manifest_file" >/dev/null

require_manifest_value "$manifest_file" environment staging
require_manifest_value "$manifest_file" version "$candidate_tag"
require_manifest_value "$manifest_file" tag "$candidate_tag"
require_manifest_value "$manifest_file" commit_sha "$candidate_commit"
require_manifest_value "$manifest_file" tree_sha "$candidate_tree"
require_manifest_value "$manifest_file" workflow.run_id "$staging_run_id"
require_manifest_value "$manifest_file" workflow.name "deploy-staging"
require_manifest_value "$manifest_file" github_artifact.id "$package_artifact_id"
require_manifest_value "$manifest_file" github_artifact.name "$package_name"
require_manifest_value "$manifest_file" package.sha256 "$computed_sha"
require_manifest_value "$manifest_file" deployment.status success
require_manifest_value "$manifest_file" deployment.run_id "$staging_run_id"

emit release_tag "$release_tag"
emit release_commit "$release_commit"
emit release_tree "$release_tree"
emit candidate_tag "$candidate_tag"
emit candidate_commit "$candidate_commit"
emit candidate_tree "$candidate_tree"
emit staging_run_id "$staging_run_id"
emit package_artifact_id "$package_artifact_id"
emit package_key "$(manifest_get "$manifest_file" storage.package_key)"
emit package_version_id "$(manifest_get "$manifest_file" storage.package_version_id)"
emit manifest_artifact_id "$manifest_artifact_id"
emit package_name "$package_name"
emit manifest_name "$manifest_name"
emit package_path "$package_file"
emit manifest_path "$manifest_file"
emit sha256 "$computed_sha"
