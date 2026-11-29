# Authentification API par tokens Sanctum

Ce document décrit l'authentification des routes API de **C2ME Chantier** par tokens personnels Laravel Sanctum et leur association obligatoire à un appareil utilisateur actif.

- Package : [`laravel/sanctum`](https://laravel.com/docs/sanctum).
- Version verrouillée : `4.5.0` (contrainte Composer `^4.0`).
- Ticket d'origine : CHAN-39 — Implémentation Laravel Sanctum.
- Évolutions liées : CHAN-45 — journalisation des événements de sécurité et gestion des appareils.
- Authentification API : Bearer Token Sanctum.
- Contrôle complémentaire : middleware `active.device`.
- Durée d'expiration configurée : 30 jours.
- Les tokens des utilisateurs doivent être associés à un appareil actif.

## Périmètre

Le périmètre couvre :

- l'authentification des routes API avec Sanctum ;
- le stockage de l'empreinte du token, jamais du secret en clair ;
- l'expiration et la révocation des tokens ;
- l'association des tokens à un appareil utilisateur ;
- le refus des tokens associés à un appareil révoqué ou sans appareil ;
- le refus des anciens tokens Sanctum non associés à un appareil ;
- la coexistence avec les rôles et permissions Spatie.

Ne sont pas décrits ici comme fonctionnalités livrées : une API métier complète, un endpoint public de création de tokens, une authentification SPA stateful par cookies ou un mécanisme spécifique de limitation de débit.

## Configuration Sanctum

### Garde et transport du token

Les routes API protégées utilisent l'en-tête HTTP :

```http
Authorization: Bearer <token>
Accept: application/json
```

La configuration `config/sanctum.php` conserve le guard `web` :

```php
'guard' => ['web'],
```

Sanctum examine ce guard avant de tenter l'authentification par Bearer Token. Le guard `web` reste également le guard par défaut de l'application.

L'authentification SPA stateful n'est pas activée dans `bootstrap/app.php` : `statefulApi()` n'est pas appelée et le middleware `EnsureFrontendRequestsAreStateful` n'est pas ajouté au groupe API. La présence de la configuration `stateful` dans `config/sanctum.php` ne signifie donc pas que le mode SPA stateful est activé.

### Expiration

La durée maximale configurée est de **30 jours** :

```php
'expiration' => 60 * 24 * 30,
```

La valeur est exprimée en minutes, soit 43 200 minutes. Un token expiré est refusé par Sanctum. Cette configuration doit être modifiée uniquement après revue de ses conséquences de sécurité et des besoins des intégrations clientes.

### Préfixe

Le préfixe est configurable par variable d'environnement et vide par défaut :

```php
'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),
```

Si un préfixe est activé, il doit être configuré de façon cohérente sur tous les environnements.

## Modèle utilisateur et stockage

Le modèle `App\Models\User` utilise le trait `Laravel\Sanctum\HasApiTokens`, en complément de ses autres traits :

- `HasFactory` ;
- `HasRoles` de Spatie Laravel Permission ;
- `Notifiable` ;
- les contrats et traits d'authentification multi-facteur utilisés par Filament.

Le secret retourné lors de la création d'un token n'est communiqué qu'une seule fois. Sanctum stocke son empreinte SHA-256 dans la colonne `token` de `personal_access_tokens`.

La table standard comporte notamment les colonnes `tokenable_type`, `tokenable_id`, `name`, `token`, `abilities`, `last_used_at`, `expires_at` et les horodatages. Le schéma applicatif est étendu pour porter `device_id), qui relie le token à son appareil enregistré.

## Association obligatoire à un appareil

### Identifiant d'appareil

L'identifiant de navigateur est un UUID aléatoire conservé dans le cookie :

```text
c2me_device_uuid
```

Le nom centralisé est défini par `App\Domains\Identity\Support\DeviceCookie::NAME`.

Cet UUID sert à retrouver l'enregistrement `UserDevice`. Il ne s'agit pas d'une empreinte matérielle ou d'un fingerprint du navigateur. Le suivi s'appuie sur cet identifiant et sur les informations de requête disponibles ; il ne doit pas être interprété comme une preuve cryptographique de l'identité physique d'un terminal.

Le cookie est configuré avec les attributs suivants par le suivi d'activité :

- durée de vie : deux ans ;
- chemin : `/` ;
- `HttpOnly` ;
- `SameSite=Lax` ;
- `Secure` lorsque la session est configurée en HTTPS ou que la requête est sécurisée.

### Enregistrement de l'appareil

Le service `DeviceActivityTracker` récupère le cookie. Si l'UUID est absent ou invalide, ou s'il correspond à un appareil appartenant à un autre utilisateur ou déjà révoqué, un nouvel UUID est généré.

L'appareil est enregistré dans le contexte de l'utilisateur authentifié. Lorsqu'un nouvel appareil est créé, l'événement de sécurité `device.registered` est enregistré dans la transaction. La notification de nouvel appareil est envoyée après le commit effectif de cette transaction.

Le suivi ne repose pas sur une collecte de fingerprint matériel.

### Création d'un token

Tout token Sanctum créé pour un utilisateur doit être associé à un appareil actif appartenant à cet utilisateur.

Le modèle applicatif `App\Domains\Identity\Models\PersonalAccessToken` applique cette règle lors de la création :

1. si un `device_id` est fourni, l'appareil correspondant doit appartenir à l'utilisateur et ne pas être révoqué ;
2. sinon, le cookie `c2me_device_uuid` doit être présent et contenir un UUID valide ;
3. l'appareil correspondant doit appartenir à l'utilisateur et être actif ;
4. son identifiant est affecté au token ;
5. en l'absence d'appareil valide, la création est refusée par une `AuthorizationException`.

Ainsi, un appel isolé à `$user->createToken()` sans appareil actif correspondant dans le contexte de la requête échoue. La création d'un token n'est pas un moyen d'enregistrer implicitement un appareil.

Exemple indicatif, à exécuter uniquement dans un contexte où le cookie correspond déjà à un appareil actif enregistré pour cet utilisateur :

```php
$newToken = $user->createToken('nom-du-client');

return response()->json([
    'token' => $newToken->plainTextToken,
]);
```

Le code appelant doit traiter l'échec de création lorsque l'appareil n'est pas associé ou n'est plus actif. Le secret `plainTextToken` ne doit être transmis au client qu'au moment de sa création, sur HTTPS.

## Contrôle d'accès des routes API

Les routes protégées sont regroupées avec les middlewares :

```php
Route::middleware(['auth:sanctum', 'active.device'])->group(function (): void {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });
});
```

Le groupe `active.device` est associé à `EnsureAccessTokenDeviceIsActive` dans `bootstrap/app.php`.

Après authentification Sanctum, le middleware vérifie que le token applicatif :

- possède un `device_id` ;
- référence un appareil existant ;
- référence un appareil dont `revoked_at` est nul.

Si le token n'est pas associé à un appareil, ou si l'appareil est absent ou révoqué, la requête est refusée avec HTTP `401 Unauthorized`.

La route `GET /api/user` est actuellement une route de vérification de l'authentification. Elle ne constitue pas une API métier.

## Compatibilité des tokens historiques

Les tokens Sanctum créés avant l'association obligatoire à un appareil peuvent ne pas posséder de `device_id`.

**Ces tokens historiques non associés sont volontairement refusés** par le middleware `active.device` avec une réponse HTTP `401`. Il s'agit d'un comportement fail-closed : un token qui ne peut pas être relié à un appareil ne peut pas bénéficier du contrôle de révocation par appareil.

### Conséquence pour les intégrations

Après déploiement de cette évolution :

- les intégrations qui utilisent encore un ancien token sans `device_id` perdent leur accès API ;
- les tokens valides doivent être renouvelés dans un contexte où un appareil actif est enregistré et reconnu ;
- les responsables des intégrations doivent être informés avant le déploiement ;
- il ne faut pas contourner le middleware ni attribuer arbitrairement un appareil à un ancien token uniquement pour rétablir son accès.

Prévoir l'inventaire des intégrations et la rotation de leurs secrets dans le plan de mise en production. La présente évolution ne fournit pas de mécanisme automatique de migration des anciens tokens.

## Révocation

La suppression d'un token le rend immédiatement inutilisable :

```php
$request->user()->currentAccessToken()->delete();
```

La suppression de tous les tokens d'un utilisateur peut être effectuée ainsi :

```php
$request->user()->tokens()->delete();
```

La révocation d'un appareil via le domaine Identity révoque également les tokens qui lui sont associés. Le middleware `active.device` bloque l'accès si l'appareil est marqué comme révoqué, même si un token associé subsiste.

La révocation d'un appareil est distincte de la révocation d'un seul token : elle concerne les accès liés à cet appareil.

## Sécurité

- Utiliser HTTPS en dehors des environnements locaux.
- Ne jamais journaliser, committer ou exposer un token en clair.
- Ne retourner `plainTextToken` qu'à sa création et uniquement au client autorisé.
- Traiter un token comme un secret équivalent à un mot de passe.
- Conserver une durée d'expiration adaptée aux usages et révoquer rapidement les tokens compromis.
- Ne pas désactiver `active.device` pour contourner un problème de compatibilité.
- Ne pas confondre UUID de cookie et preuve forte d'identité matérielle.
- Les capacités Sanctum (`abilities`) ne remplacent pas les permissions Spatie ni les Policies Laravel.

Aucun mécanisme de limitation de débit spécifique aux routes API n'est ajouté par ce périmètre. Il devra être défini lors de l'exposition des endpoints métier.

## Coexistence avec Spatie Permission et les Policies

Les mécanismes sont complémentaires :

| Mécanisme | Responsabilité | Référence |
| --- | --- | --- |
| Token Sanctum | Authentifier l'appelant API | CHAN-39 |
| Appareil actif | Vérifier l'association et l'état de l'appareil du token | CHAN-45 |
| Rôle ou permission Spatie | Vérifier un droit global | CHAN-38 / CHAN-40 |
| Policy Laravel | Autoriser une action sur une ressource | CHAN-42 |

Un utilisateur authentifié par token reste un utilisateur Eloquent standard. Ses rôles et permissions Spatie sont disponibles normalement. Les contrôles d'accès métier doivent continuer à être appliqués sur les routes et ressources concernées.

## Tests et contrôles

Les tests de `tests/Feature/Authentication/SanctumTest.php` couvrent notamment :

- la création d'un token associé à un appareil actif ;
- le stockage de l'empreinte du token et la présence de `device_id` ;
- le refus de création sans appareil actif ;
- l'authentification avec un Bearer Token valide et associé ;
- le refus d'un token invalide ;
- la révocation d'un token sans affecter les autres tokens ;
- l'expiration après 30 jours ;
- le refus d'accès anonyme ;
- la coexistence avec les rôles et permissions Spatie.

Les tests Identity complémentaires couvrent le refus des tokens associés à un appareil révoqué et le refus explicite d'un token historique sans association à un appareil.

Les suites MariaDB vérifient également le schéma et les comportements spécifiques à ce moteur.

Commandes utiles :

```powershell
php artisan test tests/Feature/Authentication/SanctumTest.php
php artisan test tests/Feature/Identity
vendor/bin/pest --configuration=phpunit.mariadb.xml
composer lint:check
composer types:check
```

La suite MariaDB nécessite une base isolée `chantier_test` déjà migrée. Ne jamais exécuter `migrate:fresh` sur une base qui n'est pas explicitement isolée.

## Références du dépôt

- [`config/sanctum.php`](../../config/sanctum.php)
- [`config/auth.php`](../../config/auth.php)
- [`app/Models/User.php`](../../app/Models/User.php)
- [`app/Domains/Identity/Models/PersonalAccessToken.php`](../../app/Domains/Identity/Models/PersonalAccessToken.php)
- [`app/Domains/Identity/Models/UserDevice.php`](../../app/Domains/Identity/Models/UserDevice.php)
- [`app/Domains/Identity/Support/DeviceCookie.php`](../../app/Domains/Identity/Support/DeviceCookie.php)
- [`app/Domains/Identity/Services/DeviceActivityTracker.php`](../../app/Domains/Identity/Services/DeviceActivityTracker.php)
- [`app/Http/Middleware/EnsureAccessTokenDeviceIsActive.php`](../../app/Http/Middleware/EnsureAccessTokenDeviceIsActive.php)
- [`routes/api.php`](../../routes/api.php)
- [`bootstrap/app.php`](../../bootstrap/app.php)
- [`tests/Feature/Authentication/SanctumTest.php`](../../tests/Feature/Authentication/SanctumTest.php)
- [Documentation Laravel Sanctum](https://laravel.com/docs/sanctum)
