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

## Service de recherche `InseeCompanyLookup` — CHAN-104

`InseeCompanyLookup` (`app/Domains/Clients/Services/InseeCompanyLookup.php`) orchestre une recherche côté serveur en déléguant la validation et l'appel distant à `InseeSireneVerifier`. Il n'effectue aucun appel HTTP direct et ne dépend ni de Filament ni de Livewire.

### Contrat

- `searchBySiren(string $siren): InseeCompanyLookupResult` interroge l'unité légale et construit la suggestion avec `InseeCompanySuggestion::fromLegalUnit()`.
- `searchBySiret(string $siret, ?string $siren = null): InseeCompanyLookupResult` interroge l'établissement et construit la suggestion avec `InseeCompanySuggestion::fromEstablishment()`. Le SIREN optionnel permet de contrôler localement la cohérence avec un SIREN déjà connu.
- La validation des identifiants (normalisation, longueur, clé Luhn, cohérence SIREN/SIRET) reste exclusivement déléguée au vérificateur. Un identifiant invalide ne déclenche aucun appel HTTP.

### Résultat métier

`InseeCompanyLookupResult` expose `identifier`, `status` (`InseeCompanyLookupStatus`), `suggestion` (`?InseeCompanySuggestion`) et `reason` (`?InseeCompanyLookupReason`). La réponse brute INSEE n'est jamais conservée ni retournée.

Statuts :

- `found` : suggestion construite et contrôlée ;
- `not_found` : identifiant valide absent du répertoire ;
- `invalid` : identifiant rejeté par la validation locale, sans appel HTTP ;
- `unavailable` : recherche impossible ou réponse inexploitable.

Motifs d'indisponibilité : `not_configured`, `connection_error`, `http_error`, `unexpected_response`, `unexpected_error`, `insufficient_data`, `inconsistent_identifiers`.

### Contrôles avant de proposer une suggestion

- Le SIREN retourné doit être strictement égal au SIREN demandé pour une recherche SIREN.
- Le SIRET retourné doit être strictement égal au SIRET demandé et son SIREN cohérent avec les neuf premiers chiffres pour une recherche SIRET. Une réponse contenant uniquement une unité légale ne confirme jamais un établissement.
- Une suggestion partielle reste autorisée si l'identité est confirmée et qu'au moins une donnée métier utile est présente (nom, nom commercial, APE, code juridique, statut administratif légal ou d'établissement, date de création ; un champ d'adresse non nul compte pour un établissement). Une adresse n'est jamais exigée pour une recherche SIREN.
- Une incohérence d'identifiants retourne `unavailable` avec `inconsistent_identifiers`. Une réponse valide mais vide ou sans donnée utile retourne `unavailable` avec `insufficient_data`.

`explanation()` fournit une explication française générique et sûre pour une future interface : elle n'expose ni clé API, ni exception, ni code HTTP, ni réponse brute.

### Récupération des établissements d'un SIREN

`InseeSireneVerifier::searchEstablishmentsBySiren()` interroge l'endpoint de recherche Sirene `GET /siret` avec les paramètres `q=siren:{siren}`, `nombre` (100 par défaut, plafonné à 1000) et `debut=0`. La réponse est lue sous la clé `etablissements`, avec le total éventuel de l'en-tête `header.total`. Les établissements retournés sont conservés côté domaine uniquement sous forme de tableaux techniques, jamais exposés à l'interface.

`InseeCompanyLookup::searchEstablishmentsBySiren()` orchestre cette recherche :

- la validation locale du SIREN reste déléguée au vérificateur, sans appel HTTP si le SIREN est invalide ;
- chaque établissement est mappé via `InseeEstablishmentSuggestion::fromEstablishment()`, qui réutilise `InseeCompanySuggestion::fromEstablishment()` sans dupliquer le mapping ;
- seuls les établissements avec un SIRET valide et cohérent avec le SIREN demandé (préfixe des neuf premiers chiffres) sont retenus et dédoublonnés ;
- le résultat `InseeEstablishmentLookupResult` expose `identifier`, `status`, `establishments`, `reason`, `total` et `truncated` ;
- la recherche est limitée à une page de 100 établissements pour maîtriser le volume et le nombre d'appels à l'API (quota public). Si le total INSEE fourni par l'en-tête de pagination dépasse le nombre d'enregistrements réellement reçus de l'API, `truncated` est vrai et l'interface l'indique. Le filtrage d'enregistrements incohérents ou dupliqués n'est jamais interprété comme une troncature ; en l'absence d'information de pagination exploitable, aucune troncature n'est annoncée ;
- un statut `not_found` (aucun établissement) ou `unavailable` (erreur technique) est distingué sans exposer de détail technique.

## Intégration dans les formulaires Clients — CHAN-104 (sous-lot 3.1)

Les pages `CreateClientPage` et `EditClientPage` partagent le trait `ManagesInseeCompanyLookup` et la zone Blade `resources/views/filament/pages/clients/partials/insee-company-lookup.blade.php`, insérée dans la section « Informations entreprise » via `ClientFormSchema`.

### Parcours de recherche SIREN

1. L'utilisateur saisit un SIREN et clique explicitement sur « Rechercher dans l’INSEE ». Aucune recherche n'est déclenchée à la frappe ou à la perte de focus.
2. La méthode Livewire `searchInseeCompany()` vérifie la permission (`clients.clients.create` à la création, `clients.clients.update` en modification), puis réinitialise l'état et la sélection précédente.
3. Pour un formulaire de type entreprise avec un SIREN renseigné, le serveur appelle `InseeCompanyLookup::searchBySiren()` puis, uniquement si l'entreprise est trouvée, `searchEstablishmentsBySiren()`.
4. L'interface affiche l'entreprise proposée (raison sociale, nom commercial, SIREN, code APE, code de forme juridique, statut administratif de l'unité légale, date de création) et les établissements associés (désignation, SIRET, code APE, état administratif, indication du siège social, adresse proposée).
5. Les champs absents sont indiqués comme non renseignés. `legal_form_code` n'est jamais converti automatiquement en `legal_form`.
6. Les statuts d'affichage sont `idle`, `loading`, `found`, `not_found`, `invalid` et `unavailable`, avec messages français génériques. En cas d'indisponibilité ou d'absence d'établissement, la saisie manuelle reste possible.

### Sélection temporaire d'un établissement

- `selectInseeEstablishment(string $siret)` vérifie côté serveur la permission et, en modification, que le client est toujours actif et non fusionné.
- Le SIRET doit appartenir à la liste des établissements issue de la recherche courante et respecter la cohérence SIREN/SIRET via `SiretRule`. Un SIRET absent, incohérent ou provenant d'une recherche antérieure est refusé (`403`).
- Le hook `updatedInseeSelectedEstablishmentSiret` neutralise également une valeur injectée directement dans l'état Livewire si elle n'est pas sélectionnable.
- La sélection est réinitialisée à chaque nouvelle recherche. Toute modification du SIREN dans `data` (hooks Livewire `updatedDataSiren` / `updatedData`) invalide également immédiatement les résultats précédents sans déclencher de nouvelle recherche ; la sélection revalide en outre côté serveur que le SIREN actuel du formulaire correspond toujours à celui de la recherche courante.
- La sélection est conservée uniquement dans l'état Livewire temporaire : aucune création d'établissement, aucune adresse et aucune modification du formulaire client.

### Sécurité et périmètre

- Seuls des tableaux blancs construits depuis les DTO métier entrent dans l'état Livewire ; aucune réponse INSEE brute, clé API, exception ou URL interne n'est exposée.
- La recherche n'applique aucune information dans `$data` et n'appelle aucune Action de création ou de modification.
- Les suggestions de doublons existantes (`searchAttachmentSuggestions`, confirmation avant création) restent indépendantes et inchangées.

## Application contrôlée des suggestions INSEE — CHAN-104 (sous-lot 3.2)

Après une recherche SIREN réussie, les deux formulaires (`CreateClientPage` et `EditClientPage`) affichent une comparaison entre les valeurs actuelles du formulaire et les propositions INSEE pour les seuls champs autorisés, avec une décision explicite par champ.

### Champs autorisés

| Champ | Colonne du formulaire |
| --- | --- |
| `legal_name` | Raison sociale |
| `trade_name` | Nom commercial |
| `siren` | SIREN |
| `ape_code` | Code APE |
| `incorporation_date` | Date de création |

Sont volontairement exclus de l'application : `legal_form_code` (jamais injecté dans `legal_form`), `siret`, les statuts administratifs, `address`, `source`, `vat_number`, `share_capital`, `website` et les champs personnalisés. Les décisions portent uniquement sur les cinq champs ci-dessus, et la fusion dans `$data` ne remplace que les champs effectivement appliqués par le DTO ; les autres clés du formulaire sont conservées.

### Décisions et comparaison

Trois décisions métier existantes sont proposées par champ : `keep` (conserver), `complete_if_empty` (compléter si vide) et `replace` (remplacer). À l'initialisation d'une recherche, une valeur actuelle non vide donne `keep`, une valeur vide avec proposition donne `complete_if_empty`, une proposition absente donne `keep` avec un champ non sélectionnable. `replace` n'est jamais présélectionné. Les décisions sont stockées dans un état Livewire verrouillé et modifiables uniquement via `setInseeFieldDecision(string $field, string $decision)`, qui vérifie la permission, la liste blanche et l'appartenance au enum `InseeFieldDecision`.

### Confirmation des remplacements

`applyInseeCompanySuggestion()` revalide la recherche courante, le SIREN du formulaire et les décisions, puis calcule les remplacements effectifs : uniquement les champs en décision `replace` ayant à la fois une valeur actuelle non vide, une proposition disponible et une valeur différente. Si aucun remplacement effectif n'existe, les décisions sont appliquées immédiatement. Sinon, aucun champ n'est modifié et une confirmation récapitulative est affichée avec les couples valeur actuelle → valeur proposée concernés.

`confirmInseeCompanySuggestionApplication()` exige une confirmation en attente et recalcule l'empreinte des remplacements à partir des valeurs courantes du formulaire, des décisions et de la proposition. Si une valeur, une décision, la proposition ou le SIREN a changé entre-temps, la confirmation est refusée et effacée sans application. `cancelInseeCompanySuggestionApplication()` annule la confirmation en attente. Toute modification de `data` ou toute nouvelle recherche efface également la confirmation en attente.

### Application et retour utilisateur

L'application réutilise `InseeCompanySuggestion::applySelectedFields()` à partir de la proposition serveur verrouillée (reconstruite depuis l'état de recherche sécurisé), des décisions validées et des valeurs courantes de `$this->data`. Seuls les champs autorisés effectivement appliqués sont fusionnés dans `$data`. Aucune Action de création ou de modification n'est appelée et aucune sauvegarde en base n'est provoquée : le formulaire habituel reste le seul moyen d'enregistrer les modifications.

Après application, un récapitulatif affiche les champs appliqués, conservés et ignorés avec leur motif, à partir des valeurs réelles de `InseeSuggestionApplicationResult`. Les décisions sont réinitialisées à partir des nouvelles valeurs courantes et l'utilisateur peut poursuivre la saisie, modifier manuellement les valeurs ou relancer une nouvelle recherche.

## Recherche SIRET et préremplissage des établissements — CHAN-104 (sous-lot 3.3)

Les modales de création et de modification d'un établissement de `ViewClientPage` (`createEstablishment` et `editEstablishment`) intègrent un panneau de recherche INSEE par SIRET, rendu par `resources/views/filament/pages/clients/partials/insee-establishment-lookup.blade.php` et inséré dans `establishmentSchema()` via un composant `View`. L'état et les actions Livewire sont portés par le trait dédié `ManagesInseeEstablishmentLookup`, distinct de `ManagesInseeCompanyLookup` : les données du formulaire établissement vivent dans l'état d'action Filament `mountedActions.{index}.data`, jamais dans `$this->data`.

### Recherche par SIRET

1. L'utilisateur saisit un SIRET puis clique explicitement sur « Rechercher dans l’INSEE ». Aucune recherche n'est déclenchée à la frappe ou à la perte de focus.
2. `searchInseeEstablishment()` vérifie côté serveur la permission `clients.clients.update`, l'activité et la non-fusion du client, puis que l'action Filament montée est bien `createEstablishment` ou `editEstablishment`. Pour la modification, l'établissement ciblé doit appartenir au client courant et ne pas être archivé.
3. Le serveur lit le SIRET dans l'état de l'action montée, transmet le SIREN du client à `InseeCompanyLookup::searchBySiret($siret, $siren)` et contrôle que la suggestion retournée correspond exactement au SIRET recherché et au SIREN du client.
4. Les statuts d'affichage sont `idle`, `loading`, `found`, `not_found`, `invalid` et `unavailable`. Un SIRET vide, invalide ou incohérent avec le SIREN du client est refusé localement sans appel HTTP. Les messages sont génériques et ne divulguent aucune clé API, exception ou réponse brute.
5. Une réponse partielle est affichée avec des valeurs « Non renseigné » ; l'absence d'une donnée INSEE n'efface jamais une valeur saisie. En cas d'indisponibilité, d'erreur HTTP, d'API non configurée ou de réponse inexploitable, la saisie manuelle et l'enregistrement habituel restent possibles.

### Désignation et siège social

- Le nom proposé suit strictement l'ordre validé : `denominationUsuelleEtablissement`, à défaut le nom commercial de l'unité légale, à défaut la raison sociale de l'unité légale. Les enseignes (`enseigne1..3Etablissement`) et `nomUsageUniteLegale` ne sont jamais utilisés. Cette règle est déjà portée par le mapping `InseeCompanySuggestion::fromEstablishment()` (`tradeName` avec repli sur `legalName` lors de la proposition).
- `InseeCompanySuggestion` expose `?bool $isHeadOffice`, extrait de `etablissementSiege` uniquement lorsqu'une valeur booléenne exploitable est fournie (`null` sinon, sans déduction depuis un autre champ). `InseeEstablishmentSuggestion` réutilise cette valeur avec repli sur `false`.
- La comparaison porte uniquement sur les deux champs applicables du formulaire établissement : `name` et `is_head_office`. Le SIRET est l'identifiant de recherche : il n'est jamais écrasé par l'application et n'est pas modifié par la recherche.

### Décisions et application contrôlée

- `InseeCompanySuggestion::applySelectedEstablishmentFields()` réutilise le mécanisme commun `applyFieldDecisions()` avec une liste blanche stricte `name` / `is_head_office` et retourne un `InseeSuggestionApplicationResult` (champs appliqués, conservés, ignorés et motifs). Les données d'unité légale, l'APE, les statuts administratifs, la forme juridique, la date de création, le SIRET, l'adresse et la source ne sont jamais applicables dans l'établissement.
- Les décisions par défaut sont `keep` pour une valeur actuelle non vide, `complete_if_empty` pour une valeur vide avec proposition disponible, et `keep` pour une proposition absente. Le booléen `false` est considéré comme une valeur existante ; `replace` n'est jamais présélectionné. Une proposition absente rend toute décision autre que `keep` refusée côté serveur (`403`).
- `applyInseeEstablishmentSuggestion()` revalide l'action montée, l'établissement appartenant au client, le SIRET courant, la cohérence avec le SIREN du client, la proposition et les décisions. Les remplacements effectifs (valeur actuelle non vide, proposition disponible et différente) affichent une confirmation récapitulative ; `confirmInseeEstablishmentSuggestionApplication()` recalcule l'empreinte SHA-256 (identifiant de recherche, SIRET, proposition, décisions, valeurs actuelles et remplacements) et compare avec `hash_equals()`. Une confirmation périmée est effacée et refusée (`403`).
- L'application ne modifie que les champs `name` et/ou `is_head_office` effectivement appliqués dans `mountedActions.{index}.data`. Elle n'appelle aucune Action de création ou de modification et ne sauvegarde rien en base : `CreateClientEstablishment` / `UpdateClientEstablishment` restent les seules voies d'enregistrement, avec leurs contrôles existants (SIRET facultatif, normalisation, cohérence SIREN/SIRET, unicité, archivage, fusion, appartenance).
- L'état INSEE est réinitialisé à chaque ouverture de modale (`beforeFormFilled`), à la fermeture (`unmountAction`) et après enregistrement. Toute modification du SIRET invalide la recherche et la confirmation ; toute modification du nom, du siège social ou d'une décision efface la confirmation en attente ; toute nouvelle recherche remplace l'état précédent.

### Adresse INSEE : affichage seul

L'adresse proposée est affichée dans un bloc distinct clairement intitulé « Adresse proposée par l’INSEE — non appliquée », avec les lignes disponibles, le code postal, la ville et le pays. Elle ne comporte aucune décision ni action d'application dans cette modale, n'est jamais injectée dans `mountedActions.{index}.data` ni dans le payload d'enregistrement de l'établissement, et aucune Action d'adresse (`CreateClientAddress`, `UpdateClientAddress`) n'est appelée. L'application des adresses est réservée au sous-lot 3.4.

### Sécurité de l'état Livewire

- Les propriétés de recherche, suggestion, décisions, remplacements en attente, empreinte et résultat d'application sont `#[Locked]`. Seuls des tableaux blancs issus des DTO sont stockés ; aucune suggestion, décision ou empreinte fournie par le navigateur n'est acceptée.
- Les hooks `updatedMountedActions()` et `updatedInteractsWithSchemas()` ne traitent que le chemin `mountedActions.{index}.data` de l'action établissement courante, sans index codé en dur.
- Toute méthode Livewire exposée vérifie la permission, le client actif non fusionné, l'action montée `createEstablishment` / `editEstablishment` et, en modification, l'appartenance et l'activité de l'établissement. Les contrôles `visible()` ne servent qu'à l'affichage.

## Limites

Cette consultation ne réalise pas de rapprochement, de rattachement d'établissement ou de dédoublonnage : ces règles restent dans CHAN-52. L'application des suggestions INSEE ne sauvegarde aucune donnée. L'application des adresses proposées par l'INSEE n'est pas encore traitée : elle relève du sous-lot 3.4.

Références officielles :

- [Catalogue des API de l'Insee](https://www.insee.fr/fr/information/8184146)
- [Consulter et télécharger la base Sirene](https://www.insee.fr/fr/information/3591226)
- [Portail API de l'Insee](https://portail-api.insee.fr/)
