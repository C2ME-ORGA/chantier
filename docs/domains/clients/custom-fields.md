# Champs personnalisés clients

Ce document décrit les règles métier des champs personnalisés du domaine Clients (CHAN-100).

## Définitions et valeurs

- Une définition porte un `code` technique généré depuis son libellé. Le code est translittéré, en minuscules avec des underscores, unique et **immuable après création**.
- Une valeur est stockée dans une seule colonne typée selon la définition : texte, entier, décimal, date, booléen ou texte technique pour les listes et URL.
- Une définition inactive, ou dont le périmètre ne correspond plus au type du client, n’est plus proposée pour une nouvelle saisie. Ses valeurs historiques restent consultables et protégées.

## Options des listes de choix

- La valeur technique d’une option est fournie à la création, reste stable et est unique au sein de la définition.
- Une option n’est **jamais supprimée physiquement**. Si elle disparaît d’une nouvelle configuration, elle est conservée avec `is_active = false`.
- Une option désactivée n’est plus proposée pour une nouvelle sélection, mais les valeurs historiques restent interprétables avec leur libellé conservé.
- L’ordre des options soumises est conservé ; les options retirées sont conservées à la suite avec `is_active = false`.

## Permissions

| Permission | Rôles | Usage |
| --- | --- | --- |
| `clients.champs_personnalises.manage` | `DIR`, `SA` | Administration des définitions |
| `clients.champs_personnalises.update` | `DIR`, `ADM` | Saisie et modification des valeurs |
| `clients.clients.view` | `DIR`, `ADM` | Consultation des valeurs |

Les contrôles sont effectués côté serveur dans les Actions métier, pas uniquement dans l’interface.

## Champs obligatoires sur une fiche client

- Le contrôle porte sur l’état final persistant du client, pas uniquement sur le payload reçu.
- Seules les définitions actives, obligatoires et de périmètre compatible sont contrôlées.
- `0` et `false` sont des valeurs renseignées ; l’absence de valeur reste distincte.
- `CreateClient` et `UpdateClient` refusent une création ou une modification qui laisserait un champ obligatoire applicable vide.
- Un utilisateur qui peut modifier le client mais pas les champs personnalisés ne peut pas contourner ce contrôle. Si une régularisation est nécessaire, le message indique qu’elle doit être réalisée par un utilisateur disposant des droits de modification des champs personnalisés.

## Fusion de clients

Le moteur de fusion réutilise `ClientMergePreflightService`, `ClientMergeDecision`, `ClientMergePlan` et `ClientMergeExecutor`.

### Comparaison et arbitrage

Pour chaque définition applicable :

| Source | Cible | Comportement |
| --- | --- | --- |
| Renseignée | Vide | Transfert automatique de la source |
| Vide | Renseignée | Conservation de la cible |
| Identique | Identique | Conservation |
| Différente | Différente | Arbitrage explicite obligatoire |
| Vide | Vide | Aucune action |

- La comparaison utilise les valeurs canoniques du type : texte technique pour les listes, chaîne décimale sans perte de précision, `1`/`0` pour les booléens, date `AAAA-MM-JJ`.
- Une définition inactive ou hors périmètre ne crée aucune obligation si elle est vide des deux côtés ; une valeur historique existante reste intégrée à la fusion.
- Aucun écrasement silencieux n’est autorisé. Une divergence exige une décision `target` ou `source`.

### Champs obligatoires pendant la fusion

Le prédiagnostic bloque la fusion lorsqu’une définition **active, obligatoire et applicable au client cible** n’a aucune valeur finale disponible :

- valeur déjà présente sur la cible : autorisé ;
- valeur uniquement sur la source, transférée automatiquement : autorisé ;
- valeurs identiques : autorisé ;
- valeurs divergentes : autorisé après décision explicite, la valeur retenue étant non vide ;
- aucune valeur sur la cible ni sur la source : **fusion refusée**.

Le conflit `required_custom_field_missing` empêche la confirmation. L’exécuteur reconstruit le plan sous verrou et vérifie à nouveau l’état final persisté de la cible après transfert des valeurs, avant la validation de la transaction. Une modification concurrente ne permet donc pas de contourner l’obligation.

### Fingerprint et verrous

Le fingerprint du plan inclut les définitions, les valeurs des deux clients, les décisions et les données de fusion existantes. L’exécution :

1. verrouille les deux clients ;
2. verrouille les définitions et les valeurs personnalisées ;
3. reconstruit le plan ;
4. compare le fingerprint ;
5. refuse toute modification détectée depuis la préparation ;
6. exécute la fusion dans une transaction unique.

### Données de la source

- Une valeur source seule est transférée vers la cible.
- Une valeur source identique à la cible ou écartée par une décision cible est retirée de la source avant son archivage.
- Une décision source remplace la valeur cible par la valeur source.
- Toute erreur pendant le transfert annule l’intégralité de la fusion.

## Références

- `app/Domains/Clients/Services/ClientCustomFieldRequirementValidator.php`
- `app/Domains/Clients/Services/ClientMergePreflightService.php`
- `app/Domains/Clients/Services/ClientMergeExecutor.php`
- `app/Filament/Pages/ClientCustomFieldDefinitionsPage.php`
- `app/Filament/Pages/ClientMergePage.php`
