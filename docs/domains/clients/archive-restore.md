# Archivage, restauration et protections Clients (CHAN-52)

Ce document décrit les mécanismes métier d'archivage et de restauration du domaine Clients. Il complète [`tracking-schema.md`](tracking-schema.md), qui décrit le socle de données.

## 1. Entités concernées

Modèles héritant de `App\Domains\Clients\Models\ArchivableModel` :

- `Client` ;
- `ClientEstablishment` ;
- `ClientContact` ;
- `ClientContactMethod` ;
- `ClientAddress` ;
- `ClientAddressType`.

Les Actions d'archivage et de restauration sont fournies pour les clients, établissements, contacts et adresses. `ClientContactMethod` et `ClientAddressType` restent archivable au niveau modèle et sont protégés contre les modifications, mais ne reçoivent pas d'Action indépendante dans cette étape : ils ne font pas partie de la liste d'Actions demandée et aucune permission dédiée ne leur est attribuée.

## 2. Actions

| Action | Permission |
| --- | --- |
| `ArchiveClient` | `clients.clients.archive` |
| `RestoreClient` | `clients.clients.restore` |
| `ArchiveClientEstablishment` | `clients.clients.archive` |
| `RestoreClientEstablishment` | `clients.clients.restore` |
| `ArchiveClientContact` | `clients.contacts.archive` |
| `RestoreClientContact` | `clients.contacts.restore` |
| `ArchiveClientAddress` | `clients.clients.archive` |
| `RestoreClientAddress` | `clients.clients.restore` |

Les établissements et les adresses utilisent les permissions de la fiche client. Les contacts utilisent leurs permissions dédiées.

Chaque Action :

- reçoit l'acteur et vérifie `$actor->can(...)` côté serveur ;
- ouvre une transaction ;
- verrouille le client puis l'entité concernée ;
- vérifie les états courants et les parents ;
- écrit l'événement dans `client_activity_logs` dans la même transaction ;
- ne réalise aucune suppression physique.

## 3. Comportement d'idempotence

- Archiver une entité déjà archivée ne modifie rien et n'écrit pas de second événement.
- Restaurer une entité déjà active ne modifie rien et n'écrit pas d'événement.
- Une fiche client fusionnée ne peut être ni archivée une nouvelle fois ni restaurée.

L'idempotence est volontaire : elle évite les doubles journaux en cas de nouvelle tentative.

## 4. Règles de parenté

- Archiver un client ne modifie pas l'état d'archivage de ses établissements, contacts, adresses ou notes.
- Archiver un établissement ne modifie pas l'état de ses contacts ou adresses.
- Un enfant ne peut pas être restauré si son client ou son établissement parent est archivé.
- Une adresse ou un contact rattaché directement au client dépend du client.
- Une adresse ou un contact rattaché à un établissement dépend de l'établissement et, indirectement, du client.
- Une fiche client fusionnée n'est jamais restaurable comme client indépendant.

## 5. Protections des écritures Eloquent

Le guard de cycle de vie est exécuté dans `ArchivableModel::save()`. Il s'applique donc aussi à :

- `save()` ;
- `saveQuietly()` ;
- `update()` ;
- `updateQuietly()` ;
- `saveMany()` ;
- aux sauvegardes effectuées sous `withoutEvents()` lorsqu'elles passent par `Model::save()`.

Règles appliquées :

- une entité archivée ne peut plus être modifiée ;
- une entité ne peut être archivée ou restaurée qu'en modifiant son seul état `archived_at` ;
- les modèles enfants non archivables utilisent le trait `GuardsClientMutation` pour contrôler leur parent ;
- les détails société et particulier, les notes, les moyens de contact et les affectations sont protégés dans les mêmes conditions.

## 6. Conflits de restauration

La restauration est refusée si elle créerait un état incohérent :

- contact principal alors qu'un autre contact principal actif existe ;
- adresse principale pour un type et un propriétaire alors qu'une autre adresse principale active existe.

Aucun autre enregistrement n'est modifié automatiquement. L'utilisateur doit résoudre le conflit explicitement.

## 7. Journal

Les Actions écrivent `archived` ou `restored` dans `client_activity_logs`. Le contexte contient uniquement des identifiants de parent et, pour un établissement, le client concerné. Aucune donnée personnelle du contact ou de l'adresse n'est recopiée.

Le journal reste append-only : ses entrées ne peuvent être ni modifiées ni supprimées via le modèle.

## 8. Limites résiduelles

Les guards Eloquent ne protègent pas :

- `DB::table(...)->update()` / `delete()` ;
- les requêtes SQL directes ;
- `insert()`, `upsert()` et les opérations de masse du Query Builder ;
- les écritures effectuées après `Model::flushEventListeners()`.

Ces opérations doivent rester exceptionnelles et passer par une Action du domaine lorsqu'elles concernent des données clients. Les contraintes SQL existantes restent le dernier rempart pour les identifiants uniques.
