# Contrat des artefacts de déploiement — schéma v2

- Dépôt : `C2ME-ORGA/chantier`.
- Branche d'intégration : `develop`.
- Stockage durable : OVHcloud Object Storage, API S3.
- Validateur : `.github/scripts/lib/manifest.php`.
- Version du contrat : `2`.

Ce document définit l'identité, le stockage et la provenance des paquets déployés. Il ne décrit pas l'exécution des déploiements par n8n, qui sera intégrée dans les lots suivants.

## 1. Principes

1. Un paquet est identifié par son SHA-256 et sa référence d'objet OVH, jamais par un identifiant GitHub Actions.
2. Le paquet construit pour une release candidate est le même paquet utilisé en staging puis promu en production. La production ne le reconstruit pas.
3. Chaque exécution de fabrication publie dans un chemin propre à son tag, commit, identifiant de run et tentative.
4. Un objet existant ne doit jamais être remplacé. L'upload doit échouer si la clé est déjà occupée.
5. Le SHA-256 est recalculé après téléchargement avant toute utilisation.
6. La version S3 du paquet est conservée pour pouvoir récupérer exactement l'objet validé.
7. Le manifeste staging est publié après validation du déploiement staging.
8. Le manifeste de production référence la clé, la version S3 et le SHA-256 du paquet staging sans créer un nouveau paquet.

Le versioning S3 conserve les versions précédentes, mais ne constitue pas à lui seul une protection contre les écrasements ou suppressions. Le contrôle de clé existante et le refus d'écrasement doivent être appliqués par le mécanisme de publication. Une protection WORM/Object Lock n'est pas présumée disponible ni activée.

## 2. Configuration OVH attendue

| Paramètre | Valeur |
| --- | --- |
| Endpoint | `https://s3.eu-west-par.io.cloud.ovh.net` |
| Région | `eu-west-par` |
| Bucket | `c2me-chantier-deployments` |
| Préfixe applicatif | `chantier/releases/` |
| Publication | Compte technique `github-deploy` |
| Lecture / orchestration | Compte technique `n8n-deploy` |

Les identifiants ne figurent jamais dans un manifeste. Le manifeste contient uniquement des références non secrètes.

## 3. Convention des clés S3

### Paquet et checksum d'une candidate

```text
chantier/releases/<candidate-tag>/<source-commit>/<staging-run-id>-<run-attempt>/
├── package.tar.gz
├── package.tar.gz.sha256
└── staging-manifest.json
```

Exemple :

```text
chantier/releases/v1.2.0-rc.1/
  0123456789abcdef0123456789abcdef01234567/
    46640000000-1/
      package.tar.gz
      package.tar.gz.sha256
      staging-manifest.json
```

Les valeurs `run_id` et `run_attempt` sont celles de l'exécution staging qui a construit le paquet. Une nouvelle tentative produit un autre préfixe et ne réutilise pas la clé précédente.

### Manifeste de production

```text
chantier/releases/<stable-version>/production/<production-run-id>-<run-attempt>/production-manifest.json
```

Le manifeste de production référence toujours le paquet RC original. Il ne crée ni ne remplace le paquet.

## 4. Structure du manifeste v2

Tous les champs sont des chaînes JSON, y compris les identifiants, tailles et numéros de tentative, afin de conserver un format uniforme avec l'outil CLI actuel.

### Champs communs

| Champ | Règle |
| --- | --- |
| `schema_version` | `2` exclusivement |
| `environment` | `staging` ou `production` |
| `version`, `tag` | Tag RC en staging ; tag stable en production |
| `channel` | `rc` en staging ; `stable` en production |
| `commit_sha`, `tree_sha` | Commit et arbre Git associés à la version publiée |
| `workflow.name` | `deploy-staging` ou `deploy-production` |
| `workflow.run_id`, `workflow.run_attempt` | Exécution du workflow qui publie le manifeste |
| `package.*` | Identité, contenu et provenance du paquet |
| `storage.*` | Références OVH S3 |
| `github_artifact.*` | Référence temporaire de transition vers le stockage OVH |
| `deployment.*` | Résultat du déploiement associé au manifeste |
| `created_at` | Date UTC ISO 8601 |

### Identité du paquet

- `package.version` : tag à partir duquel le paquet a été construit (tag RC même dans le manifeste stable).
- `package.commit_sha` et `package.tree_sha` : provenance Git réelle du paquet.
- `package.filename` : toujours `package.tar.gz`.
- `package.sha256` : empreinte SHA-256 en hexadécimal minuscule.
- `package.size_bytes` : taille strictement positive.
- `package.checksum_filename` : toujours `package.tar.gz.sha256`.
- `package.workflow_run_id` et `package.workflow_run_attempt` : exécution qui a construit le paquet.

### Stockage OVH

- `storage.provider` : `ovh-s3`.
- `storage.endpoint`, `storage.bucket`, `storage.region` : valeurs OVH attendues.
- `storage.package_key` : clé canonique du paquet.
- `storage.package_version_id` : VersionId S3 retourné à la publication.
- `storage.checksum_key` : clé canonique du checksum.
- `storage.manifest_key` : clé du manifeste publié.

Le VersionId du manifeste ne peut pas être inscrit dans le manifeste lui-même avant son upload. Il sera récupéré et transmis comme métadonnée de promotion ; le manifeste stable pourra alors conserver le VersionId du manifeste staging.

### Référence GitHub temporaire

La section `github_artifact` contient `name`, `id`, `run_id` et `run_attempt`. Elle sert uniquement à maintenir la compatibilité avec le résolveur et les artefacts GitHub Actions pendant la migration.

Elle ne constitue pas l'identité du paquet. Elle sera supprimée lorsque la promotion utilisera exclusivement OVH Object Storage.

### Déploiement staging

Pour un manifeste staging, `deployment.environment=staging`, `deployment.status=success`, `deployment.job=deploy` et les identifiants de run doivent correspondre au workflow staging. Un manifeste staging ne peut pas contenir de section `staging`.

### Promotion production

Le manifeste production contient une section `staging` avec :

- `candidate_tag`, `commit_sha`, `tree_sha` ;
- `run_id`, `run_attempt` ;
- `manifest_key`, `manifest_version_id` ;
- `package_key`, `package_version_id`, `package_sha256`.

Le validateur impose que le tag RC corresponde à la version stable, que l'arbre Git soit identique et que la clé, le VersionId et le SHA-256 du paquet soient exactement ceux référencés dans `package` et `storage`.

## 5. Validation stricte

`.github/scripts/lib/manifest.php validate <file>` refuse notamment :

- tout manifeste dont `schema_version` n'est pas `2` ;
- les anciens champs `artifact.*` et `staging_deployment.*` ;
- les clés ou objets JSON inconnus dans les sections contractuelles ;
- les références de bucket, endpoint ou région inattendues ;
- une clé de paquet non canonique ou un checksum situé dans un autre préfixe ;
- un VersionId de paquet absent ;
- un SHA-256, une taille, un commit ou une date invalide ;
- un statut de déploiement autre que `success` ;
- une provenance de production qui ne correspond pas au paquet staging.

Le schéma v1 n'est pas accepté. Il n'existe pas de conversion implicite entre v1 et v2.

## 6. Publication OVH et promotion — lot 2

### Publication staging

Le workflow `.github/workflows/deploy-staging.yml` conserve temporairement son déploiement SSH existant :

1. Le job `deploy` construit le paquet une seule fois avec `build-package.sh`.
2. Le paquet et son checksum sont publiés comme artefact GitHub Actions temporaire afin de les transférer entre jobs.
3. Le job déploie ce paquet en staging et valide le point de santé HTTP `/up`.
4. Après la réussite du déploiement et du health check, le job `publish-ovh`, associé à l'environnement GitHub `artifact-publish`, télécharge le même artefact GitHub.
5. `.github/scripts/deploy/publish-ovh-artifact.sh` normalise les noms vers `package.tar.gz` et `package.tar.gz.sha256`, puis publie le paquet, le checksum et le manifeste staging dans OVH.

Aucun paquet n'est reconstruit dans le job de publication. Les secrets OVH restent dans l'environnement `artifact-publish` ; ils ne sont pas ajoutés à l'environnement `staging`.

### Protection des objets

Chaque écriture utilise `PutObject` avec `If-None-Match: *`. OVHcloud évalue cette condition atomiquement et refuse une clé déjà occupée avec `412 Precondition Failed`. Le script ne fait aucun remplacement ni retry qui contournerait cette condition.

La publication échoue également si :

- le bucket ne retourne pas de VersionId non nul ;
- la relecture du paquet à partir du VersionId retourné échoue ;
- le SHA-256 ou la taille relus diffèrent du paquet construit ;
- le checksum relu ne correspond pas au paquet ;
- le manifeste relu diffère du manifeste validé localement.

Le script de publication est testé avec un faux endpoint S3 local : publication nominale, seconde écriture refusée, checksum local incohérent et publication du manifeste de production.

La protection est une création conditionnelle, pas une garantie WORM : un acteur autorisé à créer un delete marker ou à supprimer des versions peut toujours agir sur le bucket. Object Lock n'est ni supposé ni activé dans ce lot.

### Promotion production

Le job `validate-promotion` utilise lui aussi l'environnement `artifact-publish`. Le résolveur :

- conserve les contrôles GitHub existants sur les tags, l'ascendance, les arbres Git, les runs et les artefacts temporaires ;
- télécharge le paquet GitHub temporaire et son manifeste v2 ;
- récupère dans OVH le paquet via le `storage.package_version_id` exact ;
- compare SHA-256, taille et contenu binaire entre l'artefact GitHub et la version OVH ;
- vérifie le checksum OVH ;
- récupère le manifeste staging OVH, vérifie qu'il est identique au manifeste GitHub, et récupère son VersionId S3.

Le workflow production ne reconstruit pas le paquet. Pendant la phase transitoire, il continue à transférer le paquet depuis l'artefact GitHub ; le résolveur exige néanmoins que celui-ci soit strictement identique à la version OVH référencée.

Après le déploiement production et le health check, le workflow crée un manifeste production v2, puis le publie dans OVH par le même mécanisme conditionnel. Le manifeste production référence la clé, le VersionId et le SHA-256 du paquet RC staging ; aucun second paquet n'est publié.

### Rétention GitHub temporaire

Les artefacts GitHub Actions `chantier-package-*` et `chantier-manifest-*` sont conservés 90 jours pendant la transition, car le workflow production actuel en dépend encore. Ils ne constituent pas le stockage durable de référence. Leur suppression ou leur réduction de rétention interviendra lorsque la promotion et l'orchestration n8n utiliseront directement OVH.

### Limites de ce lot

- Les workflows de déploiement staging et production ont été adaptés au manifeste v2 et à la publication OVH.
- Le déploiement reste déclenché et exécuté directement par GitHub Actions via SSH. L'orchestration n8n n'est pas encore branchée.
- Aucun serveur, aaPanel, vhost, compte Linux ou configuration n8n n'a été modifié.
- Aucun secret n'est inscrit dans les artefacts ou manifestes.
- Aucun test de publication réel n'est lancé sur le bucket de production depuis la CI ; les tests automatisés utilisent un faux endpoint S3.
- Les artefacts GitHub Actions restent temporairement nécessaires à la promotion actuelle.

Les prochaines étapes pourront remplacer le transfert SSH par l'orchestration n8n, puis supprimer la dépendance temporaire aux artefacts GitHub Actions.
