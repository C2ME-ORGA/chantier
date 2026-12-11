# Conditions commerciales et de facturation des clients — CHAN-101

Ce document décrit les règles de la fiche de conditions commerciales du domaine Clients et le **contrat de lecture public** destiné aux autres domaines. Le consommateur cible identifié à ce jour est le domaine Projects, pour l'ouverture d'affaire (`INT-006`) ; aucun consommateur n'est encore implémenté.

## Stockage et règles métier

- Un client possède **au plus une fiche** de conditions commerciales (`client_commercial_conditions.client_id` est unique).
- La fiche est créée et modifiée uniquement par `CreateClientCommercialCondition` et `UpdateClientCommercialCondition`. Une lecture ne crée jamais de fiche.
- Les montants et taux sont stockés en `DECIMAL` et exposés par Eloquent sous forme de chaînes à deux décimales.
- La devise est non nulle, avec la valeur par défaut `EUR` en base et une normalisation équivalente dans les Actions.
- L'adresse de facturation est optionnelle. La clé étrangère est mise à `NULL` si l'adresse est supprimée physiquement ; la suppression physique des adresses étant désactivée, une adresse devient normalement **archivée**.
- Une adresse de facturation archivée reste affichée dans la fiche cliente avec un badge d'état, mais n'est plus proposée pour une nouvelle sélection.

## Contrat de lecture inter-domaines

### Emplacement et responsabilité

| Élément | Emplacement | Rôle |
| --- | --- | --- |
| Contrat public | `App\Domains\Clients\Contracts\ClientCommercialConditions` | Point d'entrée stable pour les autres domaines |
| Entrée | `App\Domains\Clients\Contracts\ClientCommercialConditionsQuery` | Identifiant du client |
| Sortie | `App\Domains\Clients\Contracts\ClientCommercialConditionsResult` | Conditions commerciales typées |
| Adresse | `App\Domains\Clients\Contracts\ClientCommercialConditionsBillingAddress` | Adresse de facturation utilisable |
| Implémentation interne | `App\Domains\Clients\Services\ClientCommercialConditionsReader` | Requête Eloquent et conversion |

Conformément à CHAN-28, un consommateur importe **uniquement** `App\Domains\Clients\Contracts\...`. Il n'importe ni Model, ni Action, ni Service, ni DTO interne, ni composant Filament ou Livewire.

### Signature

```php
use App\Domains\Clients\Contracts\ClientCommercialConditions;
use App\Domains\Clients\Contracts\ClientCommercialConditionsQuery;

$result = app(ClientCommercialConditions::class)->read(
    new ClientCommercialConditionsQuery($clientId),
);
```

La méthode `read()` :

- ne modifie aucune donnée ;
- ne crée aucune fiche ;
- n'écrit aucune entrée d'activité ;
- ne publie aucun événement ;
- ne dépend ni de Filament, ni de Livewire, ni d'une session ou d'une requête HTTP.

### Paramètre d'entrée

`ClientCommercialConditionsQuery(int $clientId)` attend un identifiant de client strictement positif. Un identifiant nul ou négatif est une erreur de programmation et lève `InvalidArgumentException`.

### Structure du résultat

`ClientCommercialConditionsResult` expose les propriétés publiques suivantes :

| Propriété | Type | Description |
| --- | --- | --- |
| `conditionId` | `int` | Identifiant de la fiche |
| `clientId` | `int` | Client interrogé |
| `paymentTermDays` | `?int` | Délai de paiement en jours |
| `paymentDueRule` | `?string` | `invoice_date` ou `end_of_month` |
| `paymentMethod` | `?string` | Mode de règlement saisi librement |
| `billingAddressId` | `?int` | Identifiant enregistré de l'adresse de facturation |
| `billingAddress` | `?ClientCommercialConditionsBillingAddress` | Adresse utilisable, ou `null` |
| `billingAddressUnavailable` | `bool` | Une adresse est enregistrée mais n'est pas utilisable |
| `latePaymentPenaltyRate` | `?string` | Taux de pénalité, chaîne décimale à deux décimales |
| `recoveryFeeAmount` | `?string` | Indemnité de recouvrement, chaîne décimale à deux décimales |
| `discountType` | `?string` | `percentage` ou `fixed_amount` |
| `discountValue` | `?string` | Valeur de la remise, chaîne décimale à deux décimales |
| `pricingCategory` | `?string` | Catégorie tarifaire |
| `currency` | `string` | Devise ISO 4217, `EUR` par défaut |
| `billingNotes` | `?string` | Informations de facturation |
| `commercialNotes` | `?string` | Informations commerciales |
| `createdAt` | `?CarbonImmutable` | Date de création de la fiche |
| `updatedAt` | `?CarbonImmutable` | Date de dernière modification |

`ClientCommercialConditionsBillingAddress` expose `id`, `label`, `line1`, `line2`, `line3`, `postalCode`, `city`, `region`, `countryCode`, `country` et `establishmentId` (`?int`).

### Client sans conditions commerciales

La lecture retourne `null` lorsqu'aucune fiche n'existe pour l'identifiant fourni. Aucune fiche par défaut n'est créée et aucune valeur commerciale n'est inventée.

Ce `null` a un seul sens : **aucune fiche de conditions commerciales n'existe pour cet identifiant**. Le contrat ne qualifie pas l'existence du client ; un identifiant inconnu produit également `null`.

### Champs facultatifs

- Les champs non renseignés sont retournés à `null`, jamais remplacés par une valeur métier arbitraire.
- `currency` est toujours renseignée (`EUR` par défaut).
- Les montants et taux restent des chaînes décimales à deux décimales, comme les casts du modèle, afin d'éviter toute perte de précision flottante.
- Les dates sont des objets `CarbonImmutable`, conformément à la configuration globale du projet (`Date::use(CarbonImmutable::class)`), ou `null` pour une ligne historique sans horodatage. Aucune conversion mutable n'est introduite.

### Adresse de facturation

L'adresse est résolue avec les **scopes d'archivage actifs** du domaine Clients :

- l'adresse doit appartenir directement au client, ou à l'un de ses établissements actifs ;
- une adresse archivée n'est pas retournée ;
- une adresse rattachée à un établissement archivé n'est pas retournée ;
- une adresse absente ou appartenant à un autre client n'est pas retournée.

Lorsqu'une adresse est enregistrée mais n'est pas utilisable :

- `billingAddressId` conserve l'identifiant enregistré **à titre informatif** ;
- cet identifiant peut correspondre à une adresse archivée, supprimée, absente ou appartenant à un autre client ;
- `billingAddress` vaut `null` ;
- `billingAddressUnavailable` vaut `true`.

`billingAddressId` ne doit **jamais** être utilisé seul pour charger ou exposer une adresse. Le consommateur doit utiliser `billingAddress` et vérifier `billingAddressUnavailable`. Il ne doit donc pas utiliser une adresse de facturation lorsque `billingAddress` est `null` ; il doit demander une adresse de remplacement ou traiter l'absence selon son propre cas d'usage.

### Autorisation et absence d'acteur

Le contrat est un **contrat système de lecture** entre domaines : il ne transporte pas d'acteur et n'applique pas de permission utilisateur. L'autorisation d'accès à l'interface ou à une opération utilisateur reste portée par la couche appelante et par les Actions du domaine Clients, qui continuent de vérifier `clients.conditions_commerciales.view`, `.create` et `.update`.

### État du client

Le contrat lit la fiche existante sans filtrer selon l'état du client. Un client archivé ou fusionné peut donc toujours être lu. Le consommateur reste responsable de vérifier l'éligibilité du client dans son propre cas d'usage.

### Performance

La lecture exécute une requête sans adresse de facturation, deux avec une adresse directe et trois avec une adresse rattachée à un établissement actif. L'adresse et l'établissement sont chargés en eager loading. Aucune boucle ni requête N+1 n'est introduite.

### Évolution

Le contrat est additif par défaut. Toute rupture de signature ou de sémantique doit être coordonnée avec les domaines consommateurs. Les Models Eloquent, Builders et Collections Eloquent ne doivent jamais traverser la frontière.

### Dérogation CHAN-28 sur le consommateur

CHAN-28 §1.2.3 exige qu'un contrat n'existe que pour un consommateur réel et interdit de créer un contrat pour anticiper un besoin hypothétique.

CHAN-101 impose toutefois explicitement un service de lecture stable dans ses livrables et ses critères d'acceptation. L'interaction `INT-006` (`Projects → Clients`) qualifie par ailleurs Projects comme consommateur cible des conditions commerciales cadre pour l'ouverture d'affaire.

Le consommateur Projects n'est pas encore implémenté. La présente livraison constitue donc une **dérogation temporaire documentée** à CHAN-28 §1.2.3, justifiée par l'exigence CHAN-101 et par l'interaction qualifiée `INT-006`. Aucun consommateur fictif n'est créé pour satisfaire la règle.

## Exemple de consommation depuis Projects (pseudo-code)

> Aucun consommateur n'est encore implémenté. L'exemple ci-dessous illustre la forme attendue de l'appel dans le futur domaine Projects, conformément à `INT-006`. Le nom de classe est indicatif et n'existe pas dans le dépôt.

```php
namespace App\Domains\Projects\Actions;

use App\Domains\Clients\Contracts\ClientCommercialConditions;
use App\Domains\Clients\Contracts\ClientCommercialConditionsQuery;

final class PrepareProjectOpeningDefaults
{
    public function __construct(
        private readonly ClientCommercialConditions $conditions,
    ) {}

    public function handle(int $clientId): void
    {
        $result = $this->conditions->read(
            new ClientCommercialConditionsQuery($clientId),
        );

        if ($result === null) {
            // Aucune fiche : appliquer les valeurs par défaut de l'ouverture d'affaire.
            return;
        }

        if ($result->billingAddressUnavailable) {
            // L'adresse enregistrée n'est plus utilisable : demander une adresse.
        }

        // Utiliser $result->paymentTermDays, $result->currency,
        // $result->discountType, $result->discountValue, etc.
    }
}
```

## Limites connues

- La fusion des clients ne transfère pas encore les conditions commerciales ; ce sujet relève d'un ticket distinct.
- Aucun instantané des conditions n'est pris lors de la création d'un devis ou d'une facture. Ce mécanisme appartiendra aux futurs modules de devis ou de facturation.
- Aucun référentiel de devises ou de modes de paiement n'est introduit : les valeurs sont exposées telles qu'elles sont stockées.
- Le contrat ne remplace pas les Actions : il ne permet aucune écriture.
