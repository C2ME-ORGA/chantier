# Référentiel clients — modèles, invariants et données de démonstration

## Archivage

Les modèles archivables utilisent le champ `archived_at` et le modèle de base `ArchivableModel`. Les requêtes standards excluent les enregistrements archivés ; les scopes `withArchived()` et `onlyArchived()` permettent respectivement de les inclure ou de les isoler.

`archive()` renseigne `archived_at` sans supprimer la ligne. `restoreArchived()` remet ce champ à `null`. Le trait Laravel `SoftDeletes` n'est pas utilisé. Les suppressions via la méthode Eloquent `delete()` sont bloquées sur les modèles archivables.

## Portée et limites des invariants Eloquent

Les contrôles de cohérence des contacts, adresses et indicateurs principaux sont exécutés par les événements de persistance des modèles concernés. Ils protègent les opérations qui passent par ces événements Eloquent.

Ils ne constituent pas une garantie d'intégrité pour toutes les voies d'écriture :

- Les opérations Query Builder ensemblistes (par exemple `DB::table(...)->update()` ou `->delete()`) et le SQL direct ne déclenchent pas les événements des modèles Eloquent. Elles peuvent donc contourner les validations implémentées dans les modèles.
- Les contrôles d'unicité réalisés par lecture puis écriture ne sont pas atomiques à eux seuls. Deux transactions concurrentes peuvent toutes deux constater l'absence de doublon puis enregistrer un état concurrent.
- Les garanties effectives au niveau de la base restent celles des contraintes et index réellement définis dans les migrations de CHAN-47. Les validations Eloquent ne doivent pas être considérées comme un substitut à une contrainte SQL.

Toute écriture directe doit donc préserver explicitement les mêmes invariants. Si une garantie stricte contre les accès concurrents est requise, elle devra être assurée au niveau transactionnel et/ou par une contrainte de base adaptée au schéma, dans le périmètre d'une évolution dédiée.

## Modèles d'association et factories

Les associations contacts/fonctions et adresses/usages sont représentées par des modèles Pivot explicites afin d'exposer leurs attributs propres (`is_primary`, timestamps) et leurs relations vers les deux entités associées. Leurs factories servent à construire des scénarios de test cohérents sans dupliquer la logique de création des associations.

## Données de démonstration

Le jeu de données du référentiel clients est composé exclusivement de données fictives (`DEMO-CLIENT-*`). Il ne doit jamais être utilisé comme source de données métier.

### Chargement

Sur un serveur de test dédié (hors production), lancer explicitement :

```bash
php artisan db:seed --class=ClientsDemoSeeder
```

Le seeder est idempotent pour ses références de démonstration : une nouvelle exécution complète les données existantes au lieu de créer un nouveau jeu de clients.

### Chargement via DatabaseSeeder

`DatabaseSeeder` charge automatiquement `ClientsDemoSeeder` uniquement lorsque l'application fonctionne dans les environnements `local` ou `testing`. Sur les autres environnements, le chargement doit être demandé explicitement avec la commande ci-dessus.

`ClientsDemoSeeder` refuse toujours de s'exécuter lorsque l'environnement Laravel est `production`.

### Précautions

- Vérifier l'environnement et la base ciblée avant d'exécuter la commande.
- Ne pas modifier les références `DEMO-CLIENT-*` pour y placer des données réelles.
- Le seeder n'est pas un outil de nettoyage : il ne supprime pas les données créées lors d'une exécution précédente.
