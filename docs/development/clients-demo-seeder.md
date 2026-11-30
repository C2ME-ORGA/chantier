# Données de démonstration — référentiel clients

Le jeu de données du référentiel clients est composé exclusivement de données fictives (`DEMO-CLIENT-*`). Il ne doit jamais être utilisé comme source de données métier.

## Chargement

Sur un serveur de test dédié (hors production), lancer explicitement :

```bash
php artisan db:seed --class=ClientsDemoSeeder
```

Le seeder est idempotent pour ses références de démonstration : une nouvelle exécution complète les données existantes au lieu de créer un nouveau jeu de clients.

## Chargement via DatabaseSeeder

`DatabaseSeeder` charge automatiquement `ClientsDemoSeeder` uniquement lorsque l'application fonctionne dans les environnements `local` ou `testing`. Sur les autres environnements, le chargement doit être demandé explicitement avec la commande ci-dessus.

`ClientsDemoSeeder` refuse toujours de s'exécuter lorsque l'environnement Laravel est `production`.

## Précautions

- Vérifier l'environnement et la base ciblée avant d'exécuter la commande.
- Ne pas modifier les références `DEMO-CLIENT-*` pour y placer des données réelles.
- Le seeder n'est pas un outil de nettoyage : il ne supprime pas les données créées lors d'une exécution précédente.
