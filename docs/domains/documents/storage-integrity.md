# Intégrité et compensation du stockage documentaire

## 1. Checksum à l'écriture

`DocumentFileStorage::store()` calcule un SHA-256 à partir du fichier temporaire
validé, avant l'écriture sur le disque privé. Le checksum est enregistré dans
`document_versions.checksum_sha256`.

Le contrôle porte sur le contenu réellement analysé, pas sur le nom fourni par
le client.

## 2. Contrôle à la lecture

Le téléchargement vérifie actuellement :

- la cohérence du chemin avec les métadonnées ;
- la taille réelle du flux via `fstat()` ;
- l'ouverture effective du flux ;
- le `rewind()` avant transfert.

Le SHA-256 n'est pas recalculé à chaque téléchargement. Cela évite une lecture
complète supplémentaire et une surcharge disproportionnée sur les fichiers
volumineux.

La taille et le checksum répondent à des finalités différentes :

- la taille détecte une troncature ou une incohérence immédiate ;
- le SHA-256 détecte une altération silencieuse du contenu.

## 3. Contrôle périodique proposé

Une vérification d'intégrité planifiée pourra être ajoutée ultérieurement :

1. sélectionner les versions par lots bornés ;
2. ouvrir chaque fichier en lecture seule ;
3. calculer le SHA-256 en streaming, sans charger le contenu en mémoire ;
4. comparer avec `checksum_sha256` ;
5. journaliser uniquement les identifiants techniques utiles :
   `document_id`, `version_id`, `storage_operation_id`, résultat et classe
   d'erreur ;
6. ne jamais journaliser le chemin physique ni le nom de stockage ;
7. signaler les anomalies pour investigation.

Le contrôle ne doit pas supprimer ni réparer automatiquement un fichier. Une
éventuelle quarantaine ou restauration doit être une décision opérationnelle
traçable.

La fréquence, la fenêtre d'exécution, la limitation de débit et le taux
d'échantillonnage restent à définir. Ce mécanisme n'est pas implémenté dans ce
lot.

## 4. Compensation

Lorsqu'une transaction échoue après l'écriture du fichier,
`DocumentStoreCompensator` applique le protocole existant :

- suppression certaine si le rollback est confirmé ;
- vérification de présence sur une connexion indépendante si l'état est
  ambigu ;
- conservation du fichier si la présence est confirmée ou indéterminée.

Si la suppression physique échoue :

- l'exception initiale de l'Action est conservée ;
- l'échec de compensation ne masque pas cette exception ;
- un log `documents.store.compensation_failed` est émis ;
- le contexte contient `storage_operation_id` et la classe de l'exception ;
- aucun chemin physique, nom de stockage ou contenu n'est journalisé.

Ce comportement est couvert par un test ciblé.

## 5. Limites

- Aucun job de vérification périodique n'est planifié dans ce lot.
- Aucun mécanisme de quarantaine ou de restauration automatique n'est ajouté.
- Le checksum reste une preuve d'écriture et un support de contrôle futur, pas
  une garantie de disponibilité permanente.
