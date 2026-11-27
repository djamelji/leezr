# 4 — Parcours actuels : scénarios exécutés et mesures

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

## Méthode et couverture
- **Clone** : clone neuf et marqué `leezr_audit_fa1`, reconstruit depuis leezr, avec les fixtures de recette et des
  personas à permissions explicites. Code de référence `3c6f217a`, servi sur 127.0.0.1:8885.
- **Exécution de ce cycle** : 36 fichiers de specs couvrant les scénarios, **89 tests** joués avec de vrais gestes dans
  Chrome.
  - Résultat : **81 réussis, 8 en échec, 4 ignorés** (au début de la recette Platform M5, faute de fixture).
  - Trace : `traces/e2e-scenarios-fa1.log`.
  - Chaque spec vérifie le **résultat métier final** : état en base, document produit, notification reçue, refus
    serveur. Un simple statut HTTP ne suffit pas.
- **Mesures de gestes reprises**, non rejouées dans ce cycle :
  - ADR-911 (13 parcours, clics comptés) ;
  - ADR-912 (matrice de 12 profils, validation groupée) ;
  - ADR-910 R0 à R7 (recettes de pré-paie, nuit, conformité).
- **Non couvert** : la campagne E2E complète (572 tests) n'a pas été rejouée sur ce code. Un premier passage a été
  interrompu à 236 tests (`../leezr-ux-simplification/wave2`).

## 4.1 Scénarios
**Légende des statuts** :
- ✔ : vérifié de bout en bout ;
- ◐ : vérifié en partie ;
- ✘ : échec ;
- ○ : non rejoué dans ce cycle.

| # | Scénario | Preuve exécutée | Statut | Gestes mesurés (actuel) | Écart principal avec la cible (§ 5) |
|---|---|---|---|---|---|
| 1 | Inscription et configuration | `audit842-m10` › inscription publique ✔ ; `adr799` B ✘ (formulation, cf. A-03) | ◐ | inscription : 1 parcours, 1 étape enregistrée une fois | l'assistant de temps de travail fonctionne ; la spec attend un ancien libellé |
| 2 | Activer des fonctionnalités | `company-module-toggle` ✔, `module-dependency` ✔ | ✔ | — | compteurs du catalogue incohérents (UX-19) |
| 3 | Administrateur limité | `adr786-rbac-recette` 4/4 ✔ ; matrice ADR-912 (12 profils) | ✔ | — | `workforce.view` ouvre trop (A-01) |
| 4 | Recruter | `audit842-files859` 3/5 ; `adr796` ✘ | ◐ | ≥ 35 interactions (ADR-911 J1) | portail recrue sans champ demandé dans le clone (A-04, hypothèse : configuration de recette absente) ; dépôt bloqué sans antivirus hors poste local |
| 5 | Contrat et mode de suivi | `workforce-contract` 3/3 ✔, `workforce-lot4-contracts` 2/2 ✔ | ✔ | — | signature en mode développement seulement |
| 6 | Plusieurs fonctions | `workforce-sp1b-activities` ✔ ; test PHP des fonctions datées | ◐ | ADR-911 J2 : 4 onglets à parcourir | les activités ne suivent pas les fonctions sur `dev` (correction dans la branche WIP) |
| 7 | Planning de la semaine | `workforce-m3-week-templates` 5/5 ✔, `lot1-drawers-publish` 2/2 ✔, `planning-905-2` 2/2 ✔ | ✔ | 451 boutons sur la page ; 5 points de départ (ADR-911 J3) | densité ; calendrier d'Absences en double |
| 8 | Retard | `c3-workday` 2/2 ✔ ; recettes R2-4 et R2-5 | ✔ (local) | — | détection non planifiée hors poste local |
| 9 | Absence | `workforce-leave-workflow` 3/3 ✔ | ✔ | — | décision possible à 3 endroits |
| 10 | Remplacement | `workforce-lot3-complement` 2/3 (le 3ᵉ ✘ : A-02) ; recette ADR-912 (titulaire exclu, 55 candidats) | ✔ | 3 menus essayés avant d'arriver (ADR-911 J5) | pas d'alerte « à couvrir » sur `dev` |
| 11 | Arrêt maladie | recette ADR-910 R3 (dossier, politique du type) | ○ (repris) | — | justificatif bloqué sans antivirus |
| 12 | Justificatif transmis et vérifié | recette R3-1 à R3-3 ; `m7-lot3-self-service` 4/4 ✔ | ◐ | — | idem ; échéances sans planificateur |
| 13 | Absence prolongée | aucune spec dédiée | ○ | — | parcours non prouvé de bout en bout |
| 14 | Erreur de pointage | `workforce-eb2-cockpit` ✔ ; recette ADR-912 (2 clics, dialogue de ce pointage) | ✔ | 2 clics depuis « À décider » | — |
| 15 | Feuilles approuvées | `workforce-timesheet-workflow` ✔, `eb3` ✔ ; recette ADR-912 (57 soumises, 20 validées en 2 clics, 37 refus motivés) | ✔ | 2 clics par lot | — |
| 16 | Pré-paie et export | `workforce-payroll-workflow` ✔, `payroll-c2-recette` 3/3 ✔ ; R1.1 (`r11-recipe`) | ◐ | — | montants indicatifs ; exports spécialisés et DSN absents |
| 17 | Contrat modifié en cours de période | recette R6 ; bandeau « à recalculer » (ADR-912) | ◐ | — | aucune spec navigateur de bout en bout |
| 18 | Prestations d'un indépendant | tests PHP `WfLot1Acts` ; 0 type d'acte dans le clone | ○ | — | aucun parcours navigateur ; configuration inexistante |
| 19 | Départ | `workforce-eb4-lifecycle` ✔, `workforce-employee-lifecycle` ✔, `adr772-document-cycles` ✔ | ✔ | — | — |
| 20 | Opérateur Platform limité | `platform-rbac-workflow` 3/3 ✔ ; matrice ADR-912 ; `audit842-m5` ✘ (fixture) | ◐ | — | pas de tableau de bord ; `manage_companies` trop large |
| T1 | Abonnement payé | `company-billing-pay` 3/3 ✔, `billing-persona-matrix` 5/5 ✔ | ◐ | — | Stripe réel absent (sandbox) |
| T2 | Campagne documentaire | `ux3-documents` 7/7 ✔ | ✔ | — | — |
| T3 | Expédition livrée | ADR-809 (non rejoué dans ce cycle) | ○ (repris) | — | — |
| T4 | Multi-sociétés | `security-cross-tenant` ✔, `workforce-two-company-isolation` 2/2 ✔ | ✔ | — | changement de société en cours de session : badge non revérifié |
| T5 | Suspension | ADR-845 et 846 (non rejoué) | ○ | — | — |
| T6 | Export de fin de relation | ADR-845 (non rejoué) | ○ | — | — |

**Bilan des 20 scénarios**
- **10 vérifiés de bout en bout** : 2, 3, 5, 7, 8, 9, 10, 14, 15, 19. Le scénario 8 ne l'est qu'en local : la
  détection est lancée par commande, faute de planificateur.
- **7 vérifiés en partie** : 1, 4, 6, 12, 16, 17, 20.
- **3 sans preuve navigateur dans ce cycle** : 11 (arrêt maladie, repris de la recette R3), 13 (prolongation), 18
  (indépendant).

## 4.2 Échecs qualifiés (pas de correction : audit)
| Réf. | Test | Qualification | Preuve |
|---|---|---|---|
| A-02 | `workforce-lot3-complement` › A (absence partielle) | **spec rendue obsolète par ADR-912** : le bouton unique « Absence » (menu) remplace « Nouvelle demande » ; deux specs ont été adaptées, celle-ci a été oubliée | le délai expire sur le bouton « Nouvelle demande » |
| A-03 | `adr799` A et B | **specs obsolètes** : les onglets du JobDomain sont 4 au lieu de 3 ; le message dit « est moins favorable » (minuscule) | texte reçu : « … (9) est moins favorable que la règle légale applicable (11…) » : le produit avertit bien |
| A-04 | `adr796`, `audit842-files859` (2 tests) | **hypothèse : configuration de recette absente du clone** (exigence « Nationalité » du poste Livreur) ; le portail recrue n'affiche alors aucun champ à remplir | capture du portail : 2 pièces, 0 champ ; non prouvé comme régression |
| A-05 | `audit842-m10` › ajout avec invitation ; `audit842-m5` | **environnement** : comptes et société fictive 106 des fixtures audit842 absents de ce clone | 401 à la connexion ; « fictitious company 106 not found » |

## 4.3 Gestes mesurés (repris d'ADR-911 et d'ADR-912)
| Parcours | Avant ADR-911 | Aujourd'hui (`3c6f217a`) |
|---|---|---|
| Décider en début de journée | 4 écrans, 4 compteurs différents | 1 compteur (badge = Accueil = page) ; liste « À décider » |
| Approuver les feuilles | 4 clics par feuille | 2 clics par lot, refus motivés |
| Corriger un pointage signalé | 2 écrans et une recherche | 2 clics |
| Remplacer un absent | titulaire proposé, puis refusé | candidats valides seulement |
| Recruter | ≥ 35 interactions, changement de page | inchangé |
| Planifier la semaine | 5 points de départ | inchangé |
| Configurer un Market (Platform) | 6 clics, 2 menus | inchangé |
