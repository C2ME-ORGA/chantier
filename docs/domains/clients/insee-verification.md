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

## Mapping et reprise contrôlée des suggestions — CHAN-104

`InseeCompanySuggestion` normalise la réponse Sirene sans persister aucune donnée ni remplacer automatiquement l'état d'un formulaire.

### Mapping

- `legal_name` provient exclusivement de `denominationUniteLegale`.
- Le nom commercial d'une unité légale provient de `denominationUsuelle1..3UniteLegale`. `nomUsageUniteLegale` n'est jamais utilisé pour une société.
- Le nom commercial d'un établissement provient de `denominationUsuelleEtablissement`, avec repli sur le nom commercial de l'unité légale. Les enseignes ne sont jamais utilisées comme nom commercial.
- `categorieJuridiqueUniteLegale` est conservée dans `legal_form_code` et n'alimente pas `legal_form`. Aucun libellé juridique n'est inventé.
- Le statut administratif de l'unité légale et celui de l'établissement sont conservés séparément.
- Pour un établissement, l'APE de l'établissement est prioritaire, avec repli sur l'APE de l'unité légale après normalisation des valeurs vides.
- Les identifiants SIREN/SIRET sont normalisés et validés avec les normalisateurs et règles existants du domaine Clients. Seuls les identifiants valides sont proposés. Une incohérence entre SIREN unité légale, SIREN établissement ou préfixe du SIRET conduit à neutraliser SIREN et SIRET ensemble. Un SIRET valide seul permet de déterminer le SIREN à partir de ses neuf premiers caractères ; aucun SIREN n'est extrait d'un SIRET invalide.
- Les valeurs non textuelles, les chaînes vides et les chaînes composées uniquement d'espaces sont traitées comme absentes. Les codes postaux et dates ne subissent aucune conversion numérique silencieuse.

### Adresse

L'adresse proposée comporte uniquement les sous-champs autorisés `line_1`, `line_2`, `line_3`, `postal_code`, `city`, `country_code` et `country`. Une adresse partielle peut être proposée sans `line_1` ; la validation obligatoire de `line_1` reste du ressort de la persistance.

- Les adresses françaises sont traitées distinctement des adresses étrangères.
- Le complément d'adresse et la distribution spéciale sont repris lorsqu'ils existent.
- Les plages de numéros de voie sont conservées avec les indices de répétition du premier et du dernier numéro lorsqu'ils sont renseignés.
- `country_code` et `country` ne sont pas déduits automatiquement en l'absence d'indicateur pays fiable. Une adresse française n'est marquée `FR` / `France` qu'en présence d'un indicateur communal français fiable et sans indicateur étranger.
- Le code pays INSEE étranger à cinq caractères n'est pas affecté à `country_code` et aucune correspondance ISO n'est fabriquée.

### Décisions explicites

`applySelectedFields()` et `applySelectedAddressFields()` appliquent une décision explicite par champ (`keep`, `complete_if_empty` ou `replace`) et retournent un `InseeSuggestionApplicationResult` contenant les valeurs, les champs appliqués, conservés et ignorés avec leur motif.

- Seuls les champs de la liste blanche sont modifiables.
- `address`, les statuts administratifs, `source`, `legal_form` et `legal_form_code` ne sont jamais repris par `applySelectedFields()`.
- `applySelectedAddressFields()` ne modifie que les sept sous-champs d'adresse autorisés et préserve systématiquement les autres clés (`label`, `types`, rattachement, indicateur principal, etc.).
- Une proposition absente n'efface jamais une valeur existante.
- La persistance ultérieure reste confiée aux Actions `CreateClientAddress` et `UpdateClientAddress`.

## Limites

Cette consultation ne réalise pas de rapprochement, de rattachement d'établissement ou de dédoublonnage : ces règles restent dans CHAN-52. Elle ne modifie aucune donnée client. L'appelant choisit explicitement les éventuelles données INSEE à proposer ou à reprendre.

Références officielles :

- [Catalogue des API de l'Insee](https://www.insee.fr/fr/information/8184146)
- [Consulter et télécharger la base Sirene](https://www.insee.fr/fr/information/3591226)
- [Portail API de l'Insee](https://portail-api.insee.fr/)
