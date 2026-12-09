# Dossier propriétaire — mise en service des modules inclus (ADR-962.29 a / 962.31)

**Décision demandée au propriétaire** : lancer, ou non, `php artisan modules:activate-included --apply` en PROD. Rien n'a été exécuté en PROD.

## Ce que fait la commande
Elle met en service, pour les sociétés **existantes**, les fonctions métier **incluses** dans leur offre qu'elles n'ont jamais mises en service. Les sociétés nouvelles les reçoivent déjà à leur création.

Un module n'est mis en service que si **toutes** ces conditions sont réunies :
1. Le droit vient du métier de la société (`EntitlementResolver`, source `jobdomain`). **Jamais une option payante** : un module tarifé proposé par le métier n'est pas offert (ADR-821).
2. Il est commercialement **inclus** dans le plan de la société, et chacune de ses dépendances aussi : aucune option Premium n'est offerte par dépendance.
3. La société **n'a jamais décidé** pour ce module : aucune ligne `company_modules`. **Un module désactivé volontairement reste désactivé.**

L'activation passe par le moteur habituel (`ModuleActivationEngine::enable`) : mêmes contrôles qu'à l'écran, **aucune facturation, aucun abonnement créé**.

## Résultat sur le clone de recette (36 sociétés)

| Étape | Résultat |
|---|---|
| Dry-run | 12 sociétés concernées, un seul module dans tous les cas : **Expéditions** (`logistics_shipments`, inclus pour le métier Transport, sans prix) |
| `--apply` | 12 activations, 0 refus |
| Second passage | 0 à faire (idempotent) |
| Abonnements | aucun créé ni modifié |

## Garanties prouvées (tests automatiques, `tests/Feature/Adr96229IncludedModulesTest.php`)
- Sans `--apply`, rien n'est écrit.
- La commande est idempotente.
- Un module désactivé par la société reste désactivé.
- Un module tarifé proposé par le métier n'est ni activé, ni affiché « Inclus ».

## Procédure proposée pour la PROD (à la décision du propriétaire)
1. Lancer d'abord le dry-run : `php artisan modules:activate-included`. Il donne la liste exacte des sociétés et des modules concernés, à relire.
2. Si la liste est validée, lancer `php artisan modules:activate-included --apply`. Pour tester d'abord sur une seule société : `--company=ID`.
3. Retour arrière, module par module : désactivation depuis la page Fonctionnalités de la société, ou `ModuleActivationEngine::disable`.

## Libellés de plan à valider (DEV seulement)

| Plan | Avant | Après |
|---|---|---|
| Starter | « Core modules only » | « Les fonctionnalités essentielles et les outils métier inclus dans votre formule » + « 1 Go de stockage » |
| Pro | « All industry modules », « Custom roles » | « Les fonctionnalités essentielles et les outils métier inclus dans votre formule » + « 20 Go de stockage » |
| Business | « Premium addons », « Advanced analytics » | « Options supplémentaires disponibles selon votre formule, facturées séparément » + « 100 Go de stockage » |

Ce changement ne touche que le texte. Prix, limites et droits sont inchangés. Le code n'applique ces libellés que sur les plans que Platform n'a pas modifiés (ADR-832).
