# Normalisation et validation des données clients — CHAN-49

## Principe

La normalisation transforme une valeur vers une représentation canonique. La validation vérifie ensuite que cette représentation respecte les règles métier. Les deux opérations sont distinctes et les règles Laravel sont réutilisables.

Le service `ClientIdentifierNormalizer` orchestre les normalizers et les règles `ValidationRule` dédiées. Il conserve les autres attributs du payload et transforme les champs optionnels absents ou vides en `null`.

## Identifiants entreprise

- `SirenNormalizer` retire les séparateurs de présentation ; `SirenRule` vérifie les neuf chiffres et la clé Luhn.
- `SiretNormalizer` retire les séparateurs ; `SiretRule` vérifie les quatorze chiffres, la clé Luhn et, si fourni, la cohérence avec le SIREN.
- `VatNumberNormalizer` met le préfixe en majuscules et retire les séparateurs ; `VatNumberRule` contrôle le pays pris en charge et la clé française.

Les informations société ne peuvent être enregistrées que sur un client de type `company`. Les établissements sont réservés aux clients de type entreprise. Les SIREN et TVA sont validés à la sauvegarde de `ClientCompanyDetail` ; le SIRET est validé à la sauvegarde de `ClientEstablishment` et rapproché du SIREN connu.

## Coordonnées

- `EmailNormalizer` supprime les espaces périphériques et passe la valeur en minuscules ; `EmailRule` contrôle ensuite le format.
- `PhoneNormalizer` supprime les séparateurs, convertit les numéros français nationaux en `+33` et le préfixe `00` en `+` ; `PhoneRule` contrôle le format E.164.

Les coordonnées sont stockées dans `ClientContactMethod`. Les canaux `email` et `phone` sont normalisés et validés lors des sauvegardes Eloquent. L'absence de moyen de contact reste autorisée : aucune ligne vide ne doit être créée.

Les détails personnels ne peuvent être rattachés qu'à un client de type `individual`.

## Référence client

`ClientReferenceGenerator` génère une référence `CLI-` suivie d'au moins six chiffres. Le modèle `Client` appelle ce service automatiquement lors de l'événement Eloquent `creating`. La modification d'une référence après création déclenche une `ValidationException`.

La contrainte SQL `UNIQUE` sur `clients.reference` complète cette protection. La génération concurrente est testée sous MariaDB avec plusieurs processus indépendants.

Le seeder de démonstration conserve ses identifiants `DEMO-CLIENT-*` en désactivant les événements Eloquent uniquement pendant la création de ces données fictives.

## INSEE

La consultation Sirene est complémentaire et facultative. Elle est déclenchée explicitement par l'appelant, après validation locale ; elle n'est pas appelée automatiquement depuis les événements de sauvegarde Eloquent. Une indisponibilité retourne le statut `unavailable` et n'empêche donc pas la persistance des données validées localement.

La réponse INSEE ne modifie jamais automatiquement les données du client. Voir [la documentation de vérification INSEE](insee-verification.md).

## Limites

Les événements Eloquent protègent les sauvegardes effectuées via les modèles. Les écritures SQL directes ou Query Builder contournent les événements et doivent être évitées pour ces entités. Les contraintes SQL uniques restent actives indépendamment de ce mécanisme.
