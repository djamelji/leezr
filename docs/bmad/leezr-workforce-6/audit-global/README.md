# Audit global métier, fonctionnel et UI/UX — Leezr Workforce (2026-11-26)

**Périmètre** : audit uniquement (aucun correctif, aucune migration, aucun push, aucun déploiement).
- Écritures de recette : sur le clone marqué `leezr_audit_ga1` uniquement.
- leezr : lectures SQL seulement.
- leezr.test : aucune connexion.

| Livrable | Fichier |
|---|---|
| A — Cartographie fonctionnelle et statuts réels | `A-cartographie.md` |
| B — Matrice des scénarios exécutés | `B-matrice-scenarios.md` |
| C — Registre d'anomalies (GA-01 à GA-36) | `C-registre-anomalies.md` |
| D — Audit UI/UX | `D-audit-ui-ux.md` |
| E — Audit des automatisations | `E-automatisations.md` |
| F — Plan de refonte par causes racines | `F-plan-refonte.md` |
| G — Synthèse décisionnelle | ci-dessous |
| H — Couverture et limites | ci-dessous |

**Preuves rejouables** :
- `scenarios/` : `lib.mjs` (banc Playwright, clone seulement) et `ga-*.mjs` ;
- `traces/*.json` : notes et réponses API en erreur ;
- `captures/*.jpg` : 137 captures.

## G — Synthèse décisionnelle

### Réponse à la question posée
**Non, pas encore.** Leezr Workforce ne permet pas aujourd'hui à une entreprise de gérer réellement sa **pré-paie** et ses **absences** sans erreur métier majeure.

- **Ce qui est solide** :
  - le dossier collaborateur : contrat, régime, mode de suivi et origine, fonctions datées ;
  - la création de créneaux, avec les contrôles de repos quotidien et de durée maximale ;
  - la détection de présence par la commande isolée ;
  - la déclaration d'absences totales et partielles en journée ;
  - la chaîne de contrôle d'un justificatif une fois le dossier ouvert : antivirus, cloisonnement santé, refus, nouvelle transmission, retard ;
  - l'aperçu de clôture des congés, honnêtement hypothétique.
- **Ce qui ne l'est pas** :
  - la préparation de paie peut être validée et exportée en excluant presque tout le monde ;
  - elle ne sait pas utiliser les feuilles hebdomadaires ;
  - elle paie du temps non travaillé et des heures non qualifiées ;
  - le « manager d'équipe » agit sur toute la société ;
  - la RH n'a aucun point d'entrée pour les justificatifs, qui ne déclenchent aucune notification ;
  - aucune règle française n'est validée, si bien que la conformité n'est jamais opposable.

### Les dix problèmes les plus graves

| # | Problème | Réf. |
|---|---|---|
| 1 | Une pré-paie est **validée par une simple note puis exportée** alors que 54 salariés sur 55 en sont exclus ; la période ne se rouvre plus | GA-01 (P0) |
| 2 | La pré-paie mensuelle **ignore les feuilles hebdomadaires** : 0 ligne et « Calculé 0 salarié » ; sinon, 220 actions manuelles par mois pour 55 salariés | GA-02 (P0) |
| 3 | Le **temps manquant partiel** (retard, départ anticipé) ne bloque ni la feuille ni la paie : 4 h non travaillées payées sans signal | GA-03 |
| 4 | **111,26 € d'heures non qualifiées** inclus dans le brut exporté | GA-04 |
| 5 | Le **manager d'équipe** lit, approuve, déclare et publie pour **toute la société**, mais ne peut pas qualifier les incidents de son équipe | GA-05, GA-20 |
| 6 | **Aucune notification d'absence** dans l'application : sujets non enregistrés en base, sur leezr aussi | GA-06 |
| 7 | **Pas de file RH des justificatifs** ; dossier d'absence ouvrable seulement depuis la Journée ; rappels et retards jamais planifiés | GA-09, GA-12 |
| 8 | Les **types d'absence existants n'ont aucune politique** (42 sur leezr) : « Congé maladie » n'exige aucun justificatif et n'est pas une maladie | GA-10 |
| 9 | **Absence de nuit coupée à minuit** ; **disponibilité décalée du fuseau** dans le calendrier (une personne absente proposée disponible) | GA-07, GA-08 |
| 10 | **Saisie manuelle de pointage sans auteur, motif ni journal**, possible pour soi-même ; feuilles approuvées avant la fin de période | GA-13, GA-14 |

### Fonctions qui paraissent opérationnelles et ne le sont pas
- **Préparation de la paie et export** : l'écran guide jusqu'à l'export, mais le résultat est incomplet et inclut des montants non qualifiés.
- **Justificatifs** :
  - délai configurable, mais aucune automatisation planifiée ni notification ;
  - inopérants sur leezr.test faute d'antivirus.
- **Manager d'équipe** : le nom du rôle promet un périmètre d'équipe qui n'existe pas pour les absences et le planning.
- **Conformité du planning (FR)** : la barre et l'aperçu existent, mais tout est « non vérifié » ; rien n'est opposable à la publication.
- **Détection de présence et rappels** : actifs dans l'écran, non exécutés sur leezr.test (signalé à l'écran pour la détection seulement).
- **Statut indépendant** : il existe, mais un contrat « freelance » sans statut reste un salarié (congés acquis, période de paie).

### Risques pour une mise en service
- **Financiers** : export de paie incomplet ou faux (GA-01 à GA-04), sans réouverture possible.
- **Juridiques** :
  - 0 règle française validée ;
  - décompte des congés en jours calendaires ;
  - données de santé nommées dans les notifications (GA-25).
- **Confidentialité et périmètre** : un manager voit les absences de toute la société (GA-05).
- **Exploitation** :
  - ClamAV, planificateur et synchronisation des sujets de notification sont des prérequis absents ou non vérifiés ;
  - aucun tableau de santé des tâches hors détection.

### Décisions à vous soumettre
D-1 à D-8 (détail dans `F-plan-refonte.md`) :
- **D-1** : relecteur juridique et validation des règles FR.
- **D-2** : décompte des congés.
- **D-3** : heures non qualifiées.
- **D-4** : modèle de période de paie.
- **D-5** : politiques des types existants.
- **D-6** : périmètres et rôle de référence de manager d'équipe.
- **D-7** : statut des contrats « freelance ».
- **D-8** : planification des justificatifs et antivirus.

## H — Couverture et limites

### Exécuté
- **Pages** : 19 pages distinctes ; 91 visites et 192 onglets cliqués, depuis les menus réels de **16 personas**.
  - **Company (13)** : propriétaire, RH sans paie, paie, manager, salarié horaire, forfait jours, multi-fonctions, indépendant, consultation, exploitation, plus les propriétaires Restauration, Coiffure et GB.
  - **Platform (3)** : opérateur non super-admin, support, super-admin (lecture, sur le clone).
- **Scénarios** : 205 étapes notées, regroupées en 62 lignes de scénario dans B : fiches (6), absences (18), justificatifs (11), planning (8), feuilles, pré-paie et congés (13), Platform (6). S'y ajoutent les vérifications de périmètre (5) et de disponibilité (7).
- **Markets** :
  - FR : Logistique, Restauration, Coiffure ;
  - GB : Market incomplet ; société sans Workforce, attendu.
- **Accessibilité** : axe sur 8 pages, sur ordinateur et sur mobile, plus le clavier.
- **Mobile, clair et sombre** : « Mon activité ».

### Non couvert, avec la raison
| Zone | Raison |
|---|---|
| Création d'un collaborateur, invitation, onboarding, signature, avenants, fin de contrat | priorité donnée aux absences et à la paie ; à couvrir dans la recette de R2 et R6 |
| Glisser-déposer, modèles, copie de semaine, échanges de créneaux, publication partielle dans l'interface | couverts par l'E2E existant (197 tests) ; non rejoués contradictoirement ici |
| Changement d'heure, Market à plusieurs fuseaux, plusieurs établissements | aucune donnée de recette multi-fuseau ; GA-08 suggère un risque fort |
| Prestations à l'acte, frais, décompte C4 (bascule datée), DSN | hors du temps imparti ; DSN non configurée |
| Absence dans une période déjà validée (régularisation) | la seule période validée l'a été en fin de recette (export) |
| Revue juridique Platform (publication, validation par un second opérateur) | aucun relecteur désigné, à ne pas simuler (règle du projet) |
| Concurrence (opérations simultanées) | non rejouée |
| leezr.test | consigne : aucune session ; seules les configurations ont été lues en SQL sur `leezr` |

### Limites de méthode
- **Données de départ** : certaines viennent de fixtures (par exemple le congé payé du 24/11 sans écriture au grand livre, d'origine fixture). Elles sont écartées des constats.
- **Temps simulé** : le passage du temps n'a été simulé qu'une fois (échéance d'un justificatif déplacée sur le clone, documentée en J-7).
- **Appels API** : certains passent par l'API du navigateur authentifié, avec la même charge utile que l'écran, pour des écritures massives ou des lectures de contrôle. Les parcours clés (types, déclarations, dépôt de fichier, captures) sont passés par l'interface.

## Clone et reproduction
- **Clone** : `leezr_audit_ga1`, marqué (`_recipe_clone_identity`), construit à partir de `leezr`. Le serveur de recette (port 8885) a été arrêté à la fin de l'audit.
- **Données ajoutées par l'audit** (dans le clone) :
  - 5 types d'absence ;
  - créneaux de décembre ;
  - absences 84 à 93 ;
  - feuilles 144 et 145 ;
  - période de paie 13 validée puis exportée.
- **Rejouer** : depuis ce dossier, définir `PWFILE`, `MYCNF`, `OUT=$PWD/captures` et `TRACES=$PWD/traces`, puis lancer `node scenarios/ga-<nom>.mjs` (après `ga-fixture.php` via `php artisan e2e:php`).
