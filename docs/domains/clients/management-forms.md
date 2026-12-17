# Formulaires de gestion du référentiel clients — CHAN-51

Ce document décrit l'implémentation des écrans de création et de modification du référentiel clients, ainsi que la gestion des données associées.

## Pages Filament

| Page | Rôle | Autorisation |
| --- | --- | --- |
| `ClientsPage` | liste et action « Nouveau client » | `clients.clients.view` |
| `CreateClientPage` | création d'un client | `clients.clients.create` |
| `EditClientPage` | modification d'un client | `clients.clients.update` |
| `ViewClientPage` | fiche client et formulaires secondaires | `clients.clients.view` |

Le formulaire principal est défini une seule fois dans `App\Filament\Pages\Clients\ClientFormSchema` et partagé entre la création et la modification. Les champs entreprise et particulier sont affichés dynamiquement selon le type sélectionné.

Les formulaires secondaires sont des modales Filament portées par `ViewClientPage` :

- établissements ;
- contacts et moyens de communication ;
- adresses et types d'adresse ;
- notes.

Les modales de création et de modification d'un établissement proposent une recherche INSEE par SIRET et une reprise explicite du nom et du siège social, sans application d'adresse ; ce parcours est décrit dans [insee-verification.md](insee-verification.md).

## Actions métier

Les règles métier sont appliquées dans `app/Domains/Clients/Actions/` :

- `CreateClient` / `UpdateClient` ;
- `CreateClientEstablishment` / `UpdateClientEstablishment` ;
- `CreateClientContact` / `UpdateClientContact` ;
- `CreateClientAddress` / `UpdateClientAddress` ;
- `AddClientNote`.

Les composants Filament se limitent à la saisie, à l'appel de l'action et à l'affichage du résultat.

## Règles métier

### Référence client

La référence est générée par `ClientReferenceGenerator` lors de la création. Elle n'est jamais proposée à la saisie et toute valeur `reference` transmise à une action est ignorée. Le garde-fou du modèle `Client` reste la protection finale.

### Changement de type

Une conversion entreprise → particulier est refusée si le client possède au moins un établissement. Le type initial et toutes les données associées sont alors conservés.

Lorsqu'une conversion est autorisée, seule la fiche de détails propre au type est remplacée (`ClientCompanyDetail` ou `ClientIndividualDetail`) dans la transaction. Les établissements, contacts et adresses ne sont ni supprimés, ni détachés, ni transformés.

### Contacts et moyens de communication

- Un contact est rattaché soit au client, soit à un établissement du client, jamais aux deux.
- L'établissement transmis est toujours résolu dans le périmètre du client.
- L'unicité du contact principal reste garantie par `ClientContact`. Un conflit produit une erreur explicite ; aucun remplacement automatique n'est effectué.
- Les moyens de communication sont ajoutés ou modifiés depuis la modale du contact. Les valeurs vides sont ignorées. La normalisation e-mail/téléphone reste assurée par `ClientContactMethod` et `ClientIdentifierNormalizer`.
- Le retrait d'un moyen existant n'est pas proposé dans CHAN-51.

### Adresses

- Une adresse est rattachée soit au client, soit à un établissement du client, jamais aux deux.
- Les types proviennent exclusivement du référentiel `ClientAddressType` actif.
- Les associations et l'indicateur `is_primary` sont synchronisés via `ClientAddressTypeAssignment` ; les règles d'unicité du modèle restent appliquées.
- Aucun type d'adresse n'est créé automatiquement.

### Notes

Les notes sont en ajout et consultation uniquement. Le contenu est obligatoire, l'auteur est forcé avec l'utilisateur authentifié et la date est préremplie à maintenant. Aucune action de modification ou de suppression n'est exposée.

## Autorisations

| Opération | Permission |
| --- | --- |
| Création client | `clients.clients.create` |
| Modification client | `clients.clients.update` |
| Établissements | `clients.clients.update` |
| Contacts et moyens de communication | `clients.contacts.create` / `clients.contacts.update` |
| Adresses | `clients.clients.update` |
| Notes | `clients.clients.update` |

Chaque action revérifie l'autorisation côté serveur, indépendamment de la visibilité des boutons.

## Transactions, concurrence et archivage

Les opérations multi-écritures sont encadrées par `DB::transaction()` : création/modification de client avec détails, contact avec moyens, adresse avec types, conversion de type.

### Contacts principaux

L'unicité du contact principal couvre le client et tous ses établissements. Cette portée ne peut pas être exprimée par un simple index unique avec le schéma actuel : les contacts rattachés à un établissement ont `client_id = NULL` et un index naïf sur `(client_id, is_primary)` autoriserait soit les doublons, soit bloquerait les contacts secondaires.

Les actions `CreateClientContact` et `UpdateClientContact` prennent donc un verrou `lockForUpdate()` sur la ligne du client avant toute écriture. Deux demandes concurrentes pour le même client sont ainsi sérialisées et la vérification du modèle s'exécute sur un état stable. Les transactions sont rejouées jusqu'à trois fois en cas de conflit de verrou.

### Moyens de communication principaux

L'unicité est limitée au couple contact / canal / type. `UpdateClientContact` verrouille également la ligne du contact avant de modifier ses moyens. Un index unique classique ne convient pas, car les lignes secondaires répètent légitimement le même tuple avec `is_primary = false`.

### Identifiants transmis par l'interface

Les identifiants de moyens de communication et d'associations de types d'adresse distinguent une valeur absente (`null` ou chaîne vide) d'une valeur fournie mais invalide. Un identifiant mal formé, inexistant, archivé ou appartenant à une autre entité est refusé ; il n'est jamais interprété comme une création.

Les types d'adresse sont vérifiés côté serveur : ils doivent exister, ne pas être archivés et être actifs. Un type désactivé est explicitement refusé.

### Archivage

Les actions vérifient systématiquement que le client, l'établissement, le contact ou l'adresse sont actifs. Aucune donnée archivée n'est modifiée, aucune donnée n'est rattachée à un parent archivé et aucune restauration automatique n'est déclenchée. L'archivage et la restauration restent hors périmètre de CHAN-51.

## Socle CHAN-52 — archivage et rapprochements

L'étape 1 de CHAN-52 prépare uniquement le stockage, sans action automatique ni interface :

- `clients.merged_into_client_id` et `clients.merged_at` conservent la destination et la date d'une future fusion, sans changer la référence historique du client source. Les relations `mergedInto` et `mergedClients` permettent de naviguer dans ce lien.
- `client_activity_logs` est le journal polymorphe des événements Clients. Il référence facultativement l'utilisateur acteur via `actor_user_id`, le sujet via `subject_type`/`subject_id`, l'action, la date d'occurrence et un contexte JSON. Aucune modification ou suppression applicative n'est exposée à ce stade.
- `client_duplicate_candidates` conserve les rapprochements potentiels, leurs niveaux, score, raisons, statut et revue. La paire est normalisée par `ClientDuplicateCandidate` et protégée par une unicité SQL sur les colonnes générées `canonical_client_id` et `canonical_candidate_client_id`. Un client ne peut pas être son propre candidat.

Les clés étrangères des clients et des journaux sont restrictives ou neutralisent l'utilisateur supprimé ; elles ne libèrent aucun identifiant légal et ne permettent pas de suppression physique des clients.

Le cycle de vie d'archivage et de restauration de l'étape 2 est documenté dans [`archive-restore.md`](archive-restore.md).

## Limites connues

- Les associations au référentiel `ClientContactFunction` ne sont pas gérées dans ce ticket ; seul le champ `job_title` est saisi.
- Le modèle actuel n'impose pas l'unicité du siège social ; aucune règle supplémentaire n'a été ajoutée.
- Si le référentiel `ClientAddressType` est vide, une adresse peut être enregistrée sans type.
- Le retrait d'un moyen de communication existant reste à traiter dans un périmètre ultérieur.

## Tests

Les tests ciblés sont situés dans :

- `tests/Feature/Domains/Clients/ClientManagementActionsTest.php` ;
- `tests/Feature/Domains/Clients/ClientEstablishmentActionsTest.php` ;
- `tests/Feature/Domains/Clients/ClientContactActionsTest.php` ;
- `tests/Feature/Domains/Clients/ClientAddressActionsTest.php` ;
- `tests/Feature/Domains/Clients/ClientNoteActionsTest.php` ;
- `tests/Feature/Filament/ClientsManagementTest.php`.

Commandes de référence :

```bash
php artisan test tests/Feature/Domains/Clients tests/Feature/Filament
composer lint:check
composer types:check
npm run build
```
