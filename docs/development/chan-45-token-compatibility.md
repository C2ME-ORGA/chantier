# Transition des tokens Sanctum historiques — CHAN-45 Lot 6

## Objectif

Inventorier les tokens Sanctum utilisateur qui ne portent pas de `device_id`, puis organiser leur renouvellement sans affaiblir le contrôle de révocation par appareil.

## Règle de sécurité

Un token historique sans `device_id` ne doit pas être associé automatiquement à un appareil à partir du seul cookie `c2me_device_uuid`. Cet UUID est un identifiant applicatif de navigateur, pas une preuve cryptographique de l'identité d'un terminal. Une association arbitraire permettrait à un ancien secret compromis de bénéficier artificiellement du contrôle de révocation d'un appareil.

Le middleware `active.device` conserve donc son comportement fail-closed : les tokens non associés restent refusés en HTTP 401. Aucun contournement temporaire ni rattachement automatique n'est introduit.

## Inventaire en lecture seule

Exécuter avant toute opération de renouvellement :

```bash
php artisan identity:audit-legacy-tokens
```

La commande liste les tokens utilisateur sans `device_id`, avec leur identifiant, l'utilisateur propriétaire, le nom du token, les dates de création, de dernière utilisation et d'expiration. Elle n'affiche jamais le hash du token ni son secret en clair et ne modifie aucune donnée.

Les tokens qui n'appartiennent pas au modèle utilisateur `App\\Models\\User` ne sont pas inclus dans cet inventaire.

## Procédure de renouvellement

Pour chaque entrée de l'inventaire :

1. Identifier le consommateur technique et son responsable (application, serveur, tâche planifiée ou intégration tierce).
2. Confirmer que l'intégration est toujours utilisée et identifier son propriétaire fonctionnel.
3. Préparer une fenêtre de rotation avec le responsable de l'intégration.
4. Faire créer un nouveau token dans un parcours authentifié où un appareil actif appartenant à l'utilisateur est déjà enregistré.
5. Déployer le nouveau secret dans le gestionnaire de secrets du consommateur, sans le committer ni le journaliser.
6. Vérifier les appels API avec le nouveau token et confirmer que son `device_id` référence l'appareil attendu.
7. Révoquer l'ancien token, puis contrôler que ses appels sont refusés.
8. Consigner la date, le responsable, le consommateur et le résultat de la rotation.

Si le propriétaire ou l'usage d'un token ne peut pas être établi, ne pas le rattacher arbitrairement : maintenir son refus et escalader l'identification avant toute réactivation.

## Sessions historiques

Les sessions web avec `device_id` nul sont distinctes des Bearer Tokens Sanctum. Leur association doit se faire dans le parcours web authentifié existant, après identification de l'utilisateur et suivi du terminal. Ne pas attribuer en masse une session à un appareil sur la seule base d'une correspondance non vérifiée.

## Contrôles de sortie

- L'inventaire est reproductible et strictement en lecture seule.
- Aucun secret ni hash de token n'est exposé par la commande.
- Chaque token encore nécessaire dispose d'un consommateur identifié et d'un plan de rotation.
- Chaque nouveau token est créé avec un appareil actif appartenant au bon utilisateur.
- L'ancien token est révoqué après validation du nouveau.
- Un token non associé ne peut pas contourner `active.device` ni la révocation.
- Les tests SQLite et MariaDB couvrent le comportement retenu.

## Limite opérationnelle

L'inventaire technique ne permet pas à lui seul d'identifier le système externe qui détient un secret. Cette correspondance doit être établie à partir des configurations de déploiement, gestionnaires de secrets, journaux d'exploitation et responsables des intégrations. Ne jamais rechercher ou exporter les secrets eux-mêmes pour établir cet inventaire.
