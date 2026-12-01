# Orchestration des déploiements par n8n

- Dépôt : `C2ME-ORGA/chantier`.
- Version n8n cible : `2.49.8`.
- Branche de travail : `feat/n8n-staging-dispatch-v2`.
- Contrat d'artefact : manifeste v2 défini dans `.github/scripts/lib/manifest.php`.
- Stockage : bucket OVH privé `c2me-chantier-deployments`.
- Ce document décrit la cible ; il ne signifie pas que les workflows n8n ou les serveurs ont été modifiés.

## 1. État de départ vérifié

### GitHub

La PR #75 est fusionnée (contrat manifeste v2 et publication OVH). La PR #77 prépare la publication différée du manifeste staging. Le lot 3.3 bascule le workflow staging vers une demande asynchrone n8n : GitHub construit le paquet, publie paquet/checksum dans OVH, puis envoie les références exactes au webhook. Le déploiement SSH et le health check sont exécutés par n8n. Le callback GitHub publie le manifeste staging après succès. La production reste sur son workflow SSH direct.

### n8n et Docker

- n8n : version 2.49.8.
- Conteneur : `n8n`.
- Réseau : `baota_net`, bridge Docker, sous-réseau `172.18.0.0/16`.
- Adresse du conteneur : `172.18.0.2`.
- Passerelle hôte : `172.18.0.1`.
- Port SSH hôte : `5679`.
- Test TCP depuis le conteneur vers `172.18.0.1:5679` : réussi.
- Volume persistant : `/www/dk_project/dk_app/n8n/n8n_WeM4/data:/home/node/.n8n`.
- Aucun montage du socket Docker ; conteneur non privilégié.

Le test TCP ne valide pas encore l'authentification SSH, la clé d'hôte ni les autorisations des comptes de déploiement.

## 2. Principes non négociables

1. Un paquet est construit une seule fois.
2. Le paquet de staging et celui promu en production sont la même version S3, identifiée par sa clé, son VersionId et son SHA-256.
3. n8n utilise exclusivement le compte OVH `n8n-deploy`, en lecture seule.
4. Aucun secret, fichier `.env` ou contenu de configuration serveur ne transite dans le paquet ou le manifeste.
5. Les comptes SSH staging et production restent distincts.
6. n8n n'accède pas directement aux répertoires applicatifs de l'hôte et ne monte pas le socket Docker.
7. Le manifeste staging n'est publié qu'après le succès du déploiement staging et de son health check.
8. Le manifeste production n'est publié qu'après le succès du déploiement production et de son health check.
9. Les demandes et résultats sont idempotents ; une répétition d'un même événement ne doit jamais provoquer un second déploiement.
10. Aucun déploiement réel n'est déclenché par les tests CI.

## 3. Flux asynchrone

### Demande GitHub Actions vers n8n

GitHub Actions valide les tags et la provenance, publie le paquet et le checksum dans OVH, puis envoie un événement au webhook n8n. Le webhook répond rapidement avec HTTP `202 Accepted` et un identifiant de corrélation. Le déploiement se déroule ensuite dans une exécution n8n indépendante.

Le webhook utilise un credential n8n Header Auth. Le payload est traité comme non fiable : dépôt, environnement, tags, identifiants de run, clés canoniques, VersionId et empreinte doivent être validés. Les métadonnées critiques sont recoupées avec le manifeste v2 téléchargé depuis OVH, et non simplement acceptées depuis la requête.

### Résultat n8n vers GitHub

Le retour asynchrone est transmis via un événement GitHub `repository_dispatch` de type `n8n_deployment_completed`, envoyé par une GitHub App dédiée à ce dépôt.

Une workflow GitHub de callback :
- refuse tout expéditeur qui n'est pas le compte Bot de la GitHub App n8n dédiée (variable de dépôt `N8N_GITHUB_APP_SLUG` obligatoire, sans suffixe `[bot]`) ;
- valide le dépôt, l'environnement, le SHA, le tag et l'identifiant de corrélation ;
- récupère le run source par son identifiant et vérifie son workflow, son événement et son attempt ;
- vérifie que le résultat correspond à une demande n8n connue ;
- publie un Check Run dédié sur le commit concerné, avec succès ou échec et un résumé sans secret.

La GitHub App dédiée doit avoir uniquement les permissions nécessaires sur ce dépôt, notamment `Contents: write` pour `repository_dispatch` et `Checks: write` si le callback crée le Check Run. Sa clé privée est stockée comme credential n8n, jamais dans le dépôt. La protection de branche devra exiger le Check Run n8n avant qu'un déploiement soit considéré comme validé.

Le callback est informatif et traçable : il ne doit jamais pouvoir déclencher un déploiement à lui seul.

## 4. Contrat de demande

Le payload proposé est versionné indépendamment du manifeste d'artefact :

```json
{
  "schema_version": 1,
  "event": "deployment.requested",
  "correlation_id": "repository:environment:run_id:run_attempt",
  "environment": "staging",
  "repository": "C2ME-ORGA/chantier",
  "tag": "v1.2.0-rc.1",
  "commit_sha": "40 caractères hexadécimaux",
  "tree_sha": "40 caractères hexadécimaux",
  "github_run_id": "identifiant numérique",
  "github_run_attempt": 1,
  "artifact_id": "identifiant numérique de l'artefact GitHub",
  "artifact_name": "chantier-package-v1.2.0-rc.1",
  "artifact": {
    "bucket": "c2me-chantier-deployments",
    "package_key": "clé S3 canonique",
    "package_version_id": "VersionId non vide",
    "checksum_key": "clé checksum canonique",
    "sha256": "64 caractères hexadécimaux minuscules",
    "size_bytes": 123456
  }
}
```

Le webhook doit refuser les environnements, dépôts, buckets, endpoints, régions et préfixes inattendus. Les identifiants de corrélation sont uniques et conservés dans le stockage d'état n8n avec un verrou/idempotency check avant tout effet de bord.

Pour staging, le manifeste de déploiement est créé et publié après le succès. Pour production, le job GitHub de validation de promotion doit fournir la référence du manifeste staging, son VersionId, et la référence exacte du paquet qu'il a validé. La production ne doit pas accepter un paquet fourni uniquement par le payload.

## 5. Séquence staging cible

1. GitHub valide le tag RC, le commit et l'arbre Git.
2. GitHub construit le paquet et publie le paquet et le checksum dans OVH avec écriture conditionnelle.
3. GitHub envoie la demande signifiée par Header Auth au webhook n8n.
4. n8n répond HTTP 202 avec le `correlation_id`.
5. n8n vérifie les métadonnées du run GitHub via l'API GitHub (dépôt, workflow, tag, commit, run_id et run_attempt), puis vérifie la clé S3 canonique, le VersionId, le checksum et la taille des objets package/checksum. Le manifeste staging v2 final n'existe pas encore à ce stade : il sera créé après le déploiement réussi.
6. n8n télécharge la version exacte du paquet par VersionId, contrôle la taille, le checksum et le SHA-256.
7. n8n se connecte via SSH à l'hôte par `172.18.0.1:5679`, avec le compte staging dédié, vérifie la clé d'hôte et transfère le paquet.
8. n8n exécute le script distant de déploiement existant et le contrôle distant, avec des arguments validés et échappés.
9. n8n vérifie le point HTTP `/up`.
10. n8n envoie le callback GitHub de succès avec les métadonnées exactes du paquet et du déploiement. Toute erreur contrôlée produit un callback d'échec et un journal de corrélation.
11. Le workflow GitHub de callback vérifie à nouveau les métadonnées du run et les objets OVH, puis publie le manifeste staging v2 avec le credential d'écriture GitHub `artifact-publish` (écriture conditionnelle et relecture par VersionId). n8n ne reçoit aucun droit d'écriture S3.

Le callback staging doit inclure `tree_sha`, `artifact_id`, `artifact_name`, les clés package/checksum canoniques, leurs VersionId, le SHA-256, la taille et `deployment_completed_at`. Le validateur refuse toute référence qui ne correspond pas au tag, au commit, au run et à la tentative attendus. Le workflow callback relit les objets par VersionId, vérifie leur empreinte et leur taille, puis construit et publie le manifeste. Le mode `--package-only` de `publish-ovh-artifact.sh` permet de publier le paquet/checksum avant déploiement sans créer de manifeste prématuré.

## 6. Séquence production cible

1. La release stable déclenche les contrôles de promotion existants.
2. GitHub vérifie l'ascendance, l'identité de la candidate RC, le manifeste staging, la clé et le VersionId exacts du paquet, le SHA-256 et la taille.
3. GitHub envoie à n8n la référence du manifeste staging et les références exactes du paquet validé.
4. n8n re-télécharge et revalide le manifeste staging et le paquet par VersionId avant toute connexion SSH.
5. n8n déploie le même paquet avec le compte production dédié.
6. n8n vérifie le script de contrôle distant et le point HTTP `/up`.
7. n8n envoie le callback GitHub de succès avec les références de promotion et les métadonnées du déploiement.
8. Le workflow GitHub de callback revalide les références exactes du paquet et du manifeste staging, puis publie le manifeste production v2 avec le credential d'écriture GitHub `artifact-publish` (écriture conditionnelle et relecture par VersionId). n8n reste en lecture seule.

Aucun rebuild, re-packaging ou nouvel upload du paquet n'est autorisé en production.

## 7. Stockage temporaire et SSH

Le répertoire temporaire sera situé dans le système de fichiers du conteneur, avec permissions restrictives, nom dérivé d'un identifiant de corrélation validé, quota/limite de taille, nettoyage en fin d'exécution et traitement des exécutions interrompues. Il ne sera pas placé dans le volume de données n8n.

Les clés privées SSH seront stockées dans des credentials n8n ou dans un mécanisme de secrets adapté, avec une clé distincte par environnement. La clé publique sera limitée au compte technique concerné et aux commandes/chemins strictement nécessaires. Les clés d'hôte SSH seront épinglées ; `StrictHostKeyChecking` restera activé.

Le test réseau a montré que `172.18.0.1:5679` est joignable depuis le conteneur. La connexion SSH complète, la vérification de clé d'hôte et les autorisations des deux comptes restent à tester avant le premier workflow réel.

## 8. Migration sans interruption

La bascule se fera par étapes :
1. Préparer le contrat webhook, les validateurs et le callback (lots 3.1 et 3.2).
2. Basculer le workflow GitHub staging vers la publication du paquet puis le dispatch n8n (lot 3.3).
3. Configurer les credentials n8n et la GitHub App, puis valider le workflow staging sur un environnement de test ou avec une simulation sans effet de bord.
4. Activer n8n staging et vérifier le callback GitHub.
5. Activer n8n production après validation explicite.
6. Retirer le SSH direct du workflow GitHub production seulement après validation explicite.
7. Retirer la dépendance aux artefacts GitHub temporaires et mettre à jour le contrat v2 si nécessaire.

La PR #75 est fusionnée. Aucun changement de serveur, de pare-feu, de conteneur, d'image Docker ou de volume n'est inclus dans cette étape. La variable de dépôt `N8N_GITHUB_APP_SLUG` devra être renseignée avec le slug de la GitHub App dédiée avant d'activer le callback ; à défaut, le workflow échoue volontairement en mode fermé.
