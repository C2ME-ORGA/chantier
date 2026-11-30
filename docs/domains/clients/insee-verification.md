# Vérification complémentaire INSEE — CHAN-49

## Principe

La validation locale du SIREN et du SIRET reste obligatoire et doit être exécutée avant toute consultation distante. La vérification Sirene est complémentaire et facultative.

Le client Laravel `InseeSireneVerifier` interroge exclusivement côté serveur l'API Sirene publique de l'Insee :

- `GET /siren/{siren}` pour une unité légale ;
- `GET /siret/{siret}` pour un établissement.

Base URL par défaut : `https://api.insee.fr/api-sirene/3.11`.

La clé d'API est transmise dans l'en-tête `X-INSEE-Api-Key-Integration`. Elle doit être configurée dans `INSEE_SIRENE_API_KEY` et ne doit jamais être envoyée au navigateur, journalisée ou ajoutée au dépôt.

## Configuration

Créer un compte sur le [portail API de l'Insee](https://portail-api.insee.fr/), souscrire à l'API Sirene avec le plan d'accès public, puis renseigner dans l'environnement serveur :

- `INSEE_SIRENE_API_KEY` : clé personnelle de l'application ;
- `INSEE_SIRENE_BASE_URL` : URL de base (facultative, valeur par défaut ci-dessus) ;
- `INSEE_CONNECT_TIMEOUT` : délai de connexion en secondes (2 par défaut) ;
- `INSEE_TIMEOUT` : délai maximal de réponse en secondes (5 par défaut).

Après modification de l'environnement en production, reconstruire le cache de configuration Laravel selon la procédure de déploiement.

## Résultats

Les méthodes `verifySiren(string $siren)` et `verifySiret(string $siret)` retournent un `InseeVerificationResult` :

- `verified` : l'API a retourné l'enregistrement demandé ; les données sont disponibles dans `data` ;
- `not_found` : l'API répond que l'identifiant n'existe pas dans le répertoire ;
- `unavailable` : la consultation n'a pas pu être menée à bien (clé absente, erreur HTTP, réseau, délai dépassé ou réponse inattendue).

Une indisponibilité n'est pas une invalidité de l'identifiant. Elle ne doit pas faire échouer la validation locale ni empêcher la création du client. Une réponse `not_found` est une information complémentaire à présenter à l'appelant ; la décision métier reste explicite et ne doit jamais entraîner d'écrasement automatique de données.

## Limites

Cette consultation ne réalise pas de rapprochement, de rattachement d'établissement ou de dédoublonnage : ces règles restent dans CHAN-52. Elle ne modifie aucune donnée client. L'appelant choisit explicitement les éventuelles données INSEE à proposer ou à reprendre.

Références officielles :

- [Catalogue des API de l'Insee](https://www.insee.fr/fr/information/8184146)
- [Consulter et télécharger la base Sirene](https://www.insee.fr/fr/information/3591226)
- [Portail API de l'Insee](https://portail-api.insee.fr/)
