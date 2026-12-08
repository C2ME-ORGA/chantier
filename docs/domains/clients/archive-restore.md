# Archivage et restauration des données clients — CHAN-52

Ce document décrit l'étape 2 de CHAN-52 : archivage et restauration logiques des clients, établissements, contacts et adresses. Aucun enregistrement client n'est supprimé physiquement.

## Périmètre

Les opérations métier passent uniquement par les Actions dédiées :

| Action | Entité | Permission |
| --- | --- | --- |
| `ArchiveClient` / `RestoreClient` | client | `clients.clients.archive` / `clients.clients.restore` |
| `ArchiveClientEstablishment` / `RestoreClientEstablishment` | établissement | `clients.clients.archive` / `clients.clients.restore` |
| `ArchiveClientContact` / `RestoreClientContact` | contact | `clients.contacts.archive` / `clients.contacts.restore` |
| `ArchiveClientAddress` / `RestoreClientAddress` | adresse | `clients.clients.archive` / `clients.clients.restore` |

Chaque Action reçoit l'utilisateur acteur, vérifie la permission côté serveur, ouvre une transaction, verrouille la hiérarchie concernée, modifie l'état d'archivage puis écrit le journal dans la même transaction. Les Actions ne réalisent jamais de suppression physique.

## Règles d'archivage

- Aucun archivage en cascade : archiver un client ou un établissement ne modifie pas l'état de ses enfants.
- Chaque entité conserve son propre `archived_at`.
- Une entité déjà archivée est laissée inchangée et ne produit aucun nouvel événement.
- Un enfant ne peut pas être archivé sous un client ou un établissement archivé.
- Une fiche client fusionnée (`merged_into_client_id` ou `merged_at`) ne peut pas être archivée comme une fiche indépendante.
- Les identifiants légaux et la référence client restent inchangés.

## Règles de restauration

- Restaurer un client ou un établissement ne restaure pas automatiquement ses enfants.
- Un enfant ne peut pas être restauré si son client ou son établissement parent est archivé.
- Une fiche source de fusion ne peut pas être restaurée comme une fiche indépendante.
- Une entité déjà active est laissée inchangée et ne produit aucun nouvel événement.
- La restauration est refusée, sans modification automatique d'autres lignes, dans les cas suivants :
  - le contact restauré est principal et un autre contact principal actif existe déjà dans le périmètre du client ;
  - l'adresse restaurée possède un type principal et une autre adresse principale active existe déjà pour ce type et ce propriétaire ;
  - le rattachement de l'entité a changé pendant l'opération ou ne correspond plus à un parent valide.

Les erreurs métier sont retournées sous forme de `ValidationException` avec un message explicite.

## Journal d'activité

Les Actions écrivent dans `client_activity_logs` avec les actions `archived` et `restored`.

Le contexte contient uniquement les identifiants utiles :

- client : `client_id` ;
- établissement : `client_id`, `client_establishment_id` ;
- contact : `client_id`, et `client_establishment_id` lorsque le contact dépend d'un établissement ;
- adresse : `client_id`, et `client_establishment_id` lorsque l'adresse dépend d'un établissement.

Le journal reste append-only. Aucune Action de modification ou de suppression du journal n'est exposée. La modification de l'entité et l'insertion du journal sont atomiques : si le journal échoue, la transaction annule la modification.

## Guards de mutation Eloquent

Le trait `GuardsClientMutation` est appliqué par `ArchivableModel` et par les modèles dépendants. Il surcharge `Model::save()` afin de couvrir les écritures Eloquent normales :

- `save()` et `update()` ;
- `saveQuietly()` et `updateQuietly()` ;
- `saveMany()` ;
- `withoutEvents()` lorsque l'écriture passe par `Model::save()`.

Les protections empêchent la modification :

- d'une entité archivée ;
- d'un établissement ou d'un enfant dont le client est archivé ou fusionné ;
- d'un contact, d'une méthode ou d'une affectation dont le contact parent est archivé ;
- d'une adresse ou d'une affectation de type dont l'adresse parente est archivée.

Modèles protégés en plus des entités archivables principales :

- `ClientCompanyDetail` et `ClientIndividualDetail` ;
- `ClientNote` ;
- `ClientContactMethod` ;
- `ClientContactFunctionAssignment` ;
- `ClientAddressTypeAssignment`.

**Limite importante :** les guards couvrent les écritures passant par `Model::save()`. Les écritures effectuées directement via le Query Builder (`DB::table()->update()`, `Model::query()->update()`) ou en SQL brut ne sont pas interceptées. Elles restent interdites par les règles applicables et ne doivent pas être utilisées pour contourner le cycle de vie.

Les méthodes bas niveau `archive()` et `restoreArchived()` de `ArchivableModel` restent des primitives de persistance. Elles vérifient désormais les prérequis de parenté et de fusion avant la transition, mais ne contrôlent ni les permissions, ni les conflits de restauration, ni la journalisation. Les Actions métier restent la voie d'utilisation normale : elles contrôlent les permissions, les parents, les fusions, les conflits et la journalisation dans une transaction.

## Modèles dépendants et référentiels

### `ClientContactMethod`

Le moyen de contact est une donnée dépendante d'un contact. Il ne dispose pas d'Action d'archivage indépendante dans cette étape. Son écriture est protégée par l'état du contact parent et de la hiérarchie client. Son archivage indépendant n'est pas exposé par une Action métier.

Conséquence sur les relations Eloquent : lorsqu'un contact est archivé, ses moyens de contact sortent de la relation `methods()` via le scope `active`. Ils ne sont pas supprimés et restent consultables avec `withArchived()`.

### `ClientAddressType`

Le type d'adresse est un référentiel autonome (code, libellé, système, actif) partagé par les adresses. Il n'appartient pas à un client donné et ne dépend donc pas des guards de parenté client. Il ne dispose pas d'Action dédiée dans les huit Actions CHAN-52. Son cycle de vie indépendant existant via `archive()` reste hors du périmètre exposé ; toute exposition future devra être arbitrée avec une permission et un workflow dédiés.

Conséquence sur les relations Eloquent : un type archivé n'est plus proposé par les contrôles de saisie existants, mais les associations historiques restent conservées. L'archivage d'un type ne modifie ni l'état des adresses ni celui de leurs associations.

## Tests

Les tests de référence sont :

- `tests/Feature/Domains/Clients/ClientArchiveActionsTest.php` ;
- `tests/Feature/Domains/Clients/ClientRestoreActionsTest.php` ;
- `tests/Feature/Domains/Clients/ClientArchivedMutationGuardsTest.php` ;
- `tests/MariaDb/ClientArchiveLifecycleTest.php`.

Commandes ciblées :

```bash
php artisan test tests/Feature/Domains/Clients/ClientArchiveActionsTest.php
php artisan test tests/Feature/Domains/Clients/ClientRestoreActionsTest.php
php artisan test tests/Feature/Domains/Clients/ClientArchivedMutationGuardsTest.php
vendor/bin/pest -c phpunit.mariadb.xml tests/MariaDb/ClientArchiveLifecycleTest.php
```
