# Socle de données Clients — archivage, doublons et fusions (CHAN-52)

Ce document décrit le socle de données ajouté par l'étape 1 de CHAN-52. Les Actions d'archivage et de restauration sont décrites dans [`archive-restore.md`](archive-restore.md). Les mécanismes de détection et de fusion restent à développer dans les étapes suivantes.

## 1. Traçabilité des fusions sur `clients`

Deux colonnes ont été ajoutées à `clients` :

| Colonne | Type | Rôle |
| --- | --- | --- |
| `merged_into_client_id` | `bigint unsigned` nullable, FK vers `clients.id` | Identifie la fiche cible lorsqu'une fiche a été absorbée par une fusion |
| `merged_at` | `timestamp` nullable | Date et heure de la fusion |

La référence métier `clients.reference` reste inchangée. Les identifiants légaux SIREN, TVA et SIRET conservent leurs contraintes d'unicité existantes, y compris pour les fiches archivées ou fusionnées.

Relations Eloquent portées par `App\Domains\Clients\Models\Client` :

- `mergedInto()` : relation `BelongsTo` vers la fiche cible ;
- `mergedSources()` : relation `HasMany` vers les fiches absorbées par la fiche courante.

La résolution des chaînes de fusion et du client final sera traitée dans une étape ultérieure.

## 2. Journal d'activité `client_activity_logs`

Table append-only destinée à historiser les événements du domaine Clients.

| Colonne | Type | Rôle |
| --- | --- | --- |
| `id` | clé primaire | Identifiant technique |
| `subject_type` | `varchar(100)` | Type du sujet concerné |
| `subject_id` | `bigint unsigned` | Identifiant du sujet concerné |
| `action` | `varchar(50)` | Action réalisée |
| `actor_user_id` | `bigint unsigned` nullable, FK vers `users.id`, `nullOnDelete` | Utilisateur à l'origine de l'action |
| `occurred_at` | `timestamp` | Date et heure de l'action |
| `context` | JSON nullable | Contexte minimal de l'action |
| `created_at`, `updated_at` | timestamps | Métadonnées de la ligne |

Index :

- `(subject_type, subject_id)` pour les recherches polymorphiques ;
- `action` ;
- `occurred_at`.

Le modèle `App\Domains\Clients\Models\ClientActivityLog` expose :

- `actor()` : relation `BelongsTo` vers `App\Models\User` ;
- `subject()` : relation polymorphique `MorphTo`.

Le journal est conceptuellement append-only. Le modèle bloque toute modification et toute suppression. Le contexte doit rester minimal et ne pas contenir de données sensibles inutiles.

Actions prévues à terme : création, modification, archivage, restauration, détection de doublons, ignorance d'un doublon et fusion. Aucun enregistrement automatique n'est implémenté dans cette étape.

## 3. Rapprochements `client_duplicate_candidates`

Table des paires de clients susceptibles d'être des doublons.

| Colonne | Type | Rôle |
| --- | --- | --- |
| `id` | clé primaire | Identifiant technique |
| `client_id` | `bigint unsigned`, FK vers `clients.id`, `restrictOnDelete` | Premier client de la paire |
| `candidate_client_id` | `bigint unsigned`, FK vers `clients.id`, `restrictOnDelete` | Second client de la paire |
| `level` | `varchar(20)` | `exact`, `strong` ou `review` |
| `score` | `tinyint unsigned` nullable | Score de rapprochement |
| `reasons` | JSON nullable | Motifs du rapprochement |
| `status` | `varchar(20)`, défaut `open` | `open`, `dismissed`, `merged` ou `stale` |
| `detected_at` | `timestamp` | Date et heure de détection |
| `reviewed_by_user_id` | `bigint unsigned` nullable, FK vers `users.id`, `nullOnDelete` | Utilisateur ayant traité le rapprochement |
| `reviewed_at` | `timestamp` nullable | Date et heure du traitement |
| `created_at`, `updated_at` | timestamps | Métadonnées de la ligne |

Index :

- index sur `client_id` et `candidate_client_id` ;
- index sur `status` ;
- index unique `client_duplicate_pair_unique` sur `(client_id, candidate_client_id)`.

### Canonicalisation de la paire

La paire est toujours stockée dans l'ordre croissant des identifiants : `client_id < candidate_client_id`. Le modèle `App\Domains\Clients\Models\ClientDuplicateCandidate` applique cet ordre lors de la sauvegarde et refuse qu'un client soit candidat de lui-même.

Ce choix garantit, sans `CHECK` ni colonne générée spécifique à un moteur, que :

- une paire `A/B` et sa paire inversée `B/A` correspondent à la même ligne ;
- la contrainte unique SQL empêche la création d'un second enregistrement pour la même paire ;
- le comportement reste compatible avec SQLite et MariaDB.

Les écritures doivent passer par le modèle ou par une Action du domaine. Une écriture SQL directe contournerait cette canonicalisation, comme pour les autres invariants Eloquent du domaine.

Le modèle `ClientDuplicateCandidate` expose :

- `client()` : relation `BelongsTo` vers le premier client ;
- `candidate()` : relation `BelongsTo` vers le second client ;
- `reviewedBy()` : relation `BelongsTo` vers l'utilisateur ayant traité le rapprochement.

Le moteur de détection et l'ignorance des rapprochements ne sont pas implémentés dans cette étape.

## 4. Invariants conservés

- Aucune suppression physique de client n'est introduite.
- Les contraintes uniques SIREN, TVA et SIRET ne sont pas modifiées.
- Une fiche archivée ou fusionnée conserve ses identifiants légaux et sa référence.
- Les nouvelles colonnes et tables sont nullables ou nouvelles : le code de la release précédente reste compatible avec le schéma.
- Les FK vers `clients` et `users` protègent l'intégrité des références.

## 5. Suite

Les étapes suivantes de CHAN-52 ajouteront les Actions d'archivage et de restauration, le moteur de détection, la fusion transactionnelle, la traçabilité applicative et les interfaces Filament.
