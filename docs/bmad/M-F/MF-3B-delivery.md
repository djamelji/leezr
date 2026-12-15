# MF-3B — Refonte commerciale : livraison (2026-12-15)

Directive : `MF-3B-directive.md`, `MF-redesign-directive.md`. Benchmark : `MF-3B-benchmark.md`. Registre des 243 surfaces : `MF-surface-registry.md`.
Captures avant/après : `captures/mf3b/` (prises sur le clone de recette marqué `leezr_recipe_md1`, 1440 px et 390 px). Données fictives.

## Gouvernance respectée
- Tarifs :
  - aucun tarif inventé : tous les prix affichés viennent de `/api/public/plans`, `/api/public/addons` et de l'aperçu de facture ;
  - aucun moteur Billing ajouté ; aucun abonnement ni droit historique modifié.
- **OD-02 ouvert.** Un prix par salarié n'est jamais présenté comme facturé.
  - Il s'affiche « Sans supplément aujourd'hui ».
  - Sur le site et à l'inscription, le tarif annoncé est dit « pas encore appliqué ».
- Aucune intervention PROD ; aucun push `main`.

## Commits (branche dev)
| Commit | Contenu |
|---|---|
| 214a7a0c | Site public reconstruit et inscription avec offre en direct ; budget du catalogue public à 120/min. |
| b8415647 | Catalogue Modules Company en sections ; benchmark. |
| c1148409 | Recommandation taille + besoins à l'inscription ; OD-02 respecté. |
| e02f3c39 | Abonnement Company vu d'ensemble (modèle Stripe) ; factures 9 → 6 colonnes. |
| f17d9d2f | Tableau de bord Facturation Platform ; vocabulaire « option » unifié ; plans traduits. |
| (ce commit) | Tarif annoncé sous la description (site) ; registre ; captures ; livraison. |

## Interfaces transformées
| Surface | URL DEV | Avant → après | Gains |
|---|---|---|---|
| Site public | https://dev.leezr.com/ | `before/after-pu-landing(-mobile).jpg` | Positionnement B2B, aperçus produit illustratifs, tarifs chiffrés (plans, annuel avec économie calculée, modules inclus avec le métier, options avec prix et dépendances), FAQ, SEO, animations avec `prefers-reduced-motion`. |
| Inscription | https://dev.leezr.com/register | `before/after-pu-register(-mobile).jpg`, `after-pu-register-recommendation.jpg` | Offre en direct à chaque étape. « De quoi avez-vous besoin ? » : taille + besoins → une recommandation expliquée, appliquée au clic (exemple : 6-15 + planning + paie → Pro + Planning + Paie + Congés requis, 77,00 € HT). Champs facultatifs repliés ; plan repris depuis les tarifs. |
| Modules Company | https://dev.leezr.com/company/modules | `before/after-co-modules(-mobile).jpg` | Filtres remplacés par des sections : recommandé, en service (liste compacte), à ajouter (prix visible), autre offre, bientôt. |
| Abonnement Company | https://dev.leezr.com/company/billing/plan | `before/after-co-billing-plan(-mobile).jpg` | Lignes de l'abonnement avec prix, y compris les options incluses ou sans supplément. Moyen de paiement, 4 dernières factures en PDF, action « Payer » quand un montant reste dû. Libellé « le Renouvellement en attente » corrigé. Métier verrouillé affiché comme un fait, plus comme une alerte. |
| Factures Company | https://dev.leezr.com/company/billing/invoices | `before/after-co-billing-invoices.jpg` | 9 → 6 colonnes : période sous le numéro, HT + TVA sous le montant. |
| Facturation Platform | https://dev.leezr.com/platform/billing/overview | `before/after-pl-billing-overview.jpg` | 4 indicateurs clés en grand, 4 secondaires sur une ligne. 4 alertes et la carte « Santé du système » fusionnées en une liste « À traiter » ; chaque ligne ouvre son onglet. Bouton Paramètres conservé. |
| Commercialisation d'un module | https://dev.leezr.com/platform/modules/workforce_planning/commercial | `before/after-pl-module-commercial.jpg` | Noms de plans au lieu des clés. « addon / extension / jobdomain » → « option / métier ». Prix « +29 € HT/mois ». |
| Catalogue des plans | https://dev.leezr.com/platform/catalog/plans | `before/after-pl-catalog-plans.jpg` | Fonctionnalités dans la langue de l'interface, compteur d'entreprises traduit. |

## Capacités backend nouvellement exploitées
- `/api/public/addons` (prix, dépendances, `seat_pricing`) et `/api/public/plans/preview` sur le site public.
- `limits.members` des plans pour la recommandation de l'inscription.
- Aperçu de la prochaine facture (lignes plan et options) et liste des factures, réunis dans le vu d'ensemble Company.
- `recovery-status` : chaque compteur relié à l'onglet où l'on agit.

## Éléments retirés
- Les chips de filtre du catalogue Modules, remplacés par des sections.
- Sur Platform : la bannière explicative du tableau de bord Facturation, les 4 alertes empilées et la carte « Santé du système » en doublon.
- Dans la liste des factures Company : les colonnes Période, HT et TVA, devenues des lignes secondaires.
- Le libellé de prix par salarié présenté comme facturé (OD-02).

## Qualification
- E2E sur le clone :
  - `mf3a-commercial-recipe` 3/3 et `mf3b-commercial-recipe` 2/2 ;
  - `company-module-toggle` et `commercial-catalog-p0a` 3/3 ;
  - `company-billing-overview` 6/6 et `platform-billing-overview-ui` 1/1.
- JS : `pnpm test:js` sans échec. Invariants, Architecture et Boundary verts.
- Suite PHP complète locale : 6630 tests, 0 échec (8 ignorés). CI SQLite + MariaDB : voir le rapport final.

## Constat hors périmètre (à arbitrer)
Sur le clone, deux factures anciennes sont stockées avec `status = paid` et `amount_due = 1188` (INV-2026-000001 et 000002). La page affiche donc « Payée » avec un reste dû. Ce sont des données de recette ; aucune donnée n'a été modifiée. Il faut vérifier si un chemin du code peut produire cet état.
