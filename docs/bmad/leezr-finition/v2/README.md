# LEEZR — Plan directeur de finition, version arbitrable (v2, 2026-11-27)

**Objet** : la v2 répond à votre arbitrage ADR-914 du 27/11.
- Elle **clôt le cadrage**. Ce n'est pas un nouvel audit.
- **Aucune fonctionnalité développée.** Aucun push, déploiement, migration, `system:sync` ni écriture sur une base réelle.
- Seules écritures : le clone marqué `leezr_audit_fa1` (une exigence de poste recopiée, des recettes jouées).
- Les specs temporaires sont archivées dans `../traces/verif-914b/`, pas dans `tests/e2e`.

| # | Livrable demandé | Fichier |
|---|---|---|
| 1 | Architecture de navigation corrigée | `01-navigation.md` |
| 2 | Parcours Company, Employee et Platform | `02-parcours.md` |
| 3 | Décisions encore ouvertes, avec leur formulation exacte | `03-decisions.md` |
| 4 | Relevé des huit échecs E2E (et des 3 scénarios non exécutés) | `04-releve-echecs-e2e.md` |
| 5 | Fonctionnalités prêtes et non prêtes | `05-fonctionnalites.md` |
| 6 | Programme de développement ordonné (0, A–H, 10 rubriques par phase) | `06-programme.md` |
| 7 | Premier périmètre commercialisable | `07-perimetre-commercialisable.md` |
| 8 | Matrice GO / NO-GO par fonctionnalité et par phase | `08-matrice-go-nogo.md` |
| 9 | FA-32 : politiques d'absence (prérequis fonctionnel) | `09-fa32-politiques-absence.md` |
| 10 | Phase 0 : plan d'exécution de la sécurité | `10-phase0-securite.md` |
| 11 | Ouverture de la phase A : décisions, navigation finale, prérequis, risques | `11-ouverture-phase-a.md` |

## Ce qui change par rapport à la v1
| Sujet | v1 | v2 |
|---|---|---|
| Décisions | onglet « À décider » sur l'Accueil | **widget des décisions conservé** ; la liste détaillée n'est atteinte que depuis le widget ; ni entrée de menu ni onglet (DP-1) |
| Vue RH | devenait l'Accueil | sa journée en direct devient **Planning › Aujourd'hui** ; l'Accueil garde sa forme `3c6f217a` |
| Planning | calque des absences | **espace de gestion du travail** : créneaux, disponibilités, remplacements, couverture, présences et état des feuilles, au même endroit |
| Absences | page RH recentrée | entrée **justifiée** pour la RH seulement (persona, confidentialité, travail en série) ; un gestionnaire n'en a pas besoin |
| Temps et paie | regroupés | **séparés** (personas, confidentialité, rythme) et reliés par les données et les liens profonds |
| Réglages | hub unique qui regroupe tout | groupe **Administration** : Entreprise, Organisation du travail, Accès et rôles, Fonctionnalités, Abonnement, Configuration avancée. L'exploitation technique reste à Platform. DP-2 reste ouverte. |
| Embauches, Contrats | filtre et vue de l'annuaire | **gardés** : ce sont des pages collectives utiles. Contrats est restreint au droit contrat. |
| Objectif « ≤ 7 entrées » | critère de sortie | **retiré** : on juge l'absence de doublon, de permission voisine et de terme interne |
| Échecs E2E | 6 expliqués sur 8 ; A-04 « hypothèse » | **les 8 démontrés et rejoués avec succès** ; 1 défaut produit réel (FA-31) ; A-04 levée |
| Scénarios 11, 13, 18 | sans preuve | **joués dans le navigateur** : 11 ✔, 13 ◐, 18 ✔ ; 2 constats (FA-32 P1, FA-33) |

## Ce qu'il faut retenir
1. **Le produit est plus solide que ne le laissait la v1.**
   - Les 8 échecs ne cachaient aucune régression. On y trouve des specs obsolètes, des fixtures non autonomes et un mode
     d'antivirus inadapté.
   - Un seul défaut réel apparaît : une clé interne visible (FA-31).
   - Les 20 scénarios ont désormais une preuve : 12 complets, 8 partiels.
2. **Un défaut P1 nouveau touche la commercialisation (FA-32).**
   - Dans toutes les sociétés existantes, le « Congé maladie » n'exige pas de justificatif et ne peut pas être prolongé
     tant que la RH n'a pas confirmé la politique proposée.
   - Rien ne le lui demande en dehors de l'onglet Configuration. DP-11 propose de l'amener dans l'assistant et dans les
     décisions, **sans** fixer le contenu juridique (DP-3).
3. **Une correction de méthode.** Le premier passage de la v1 a servi un build frontal antérieur à la référence (§ 4.0).
   Toutes les relances v2 portent sur un build reconstruit. Une garde est prévue en phase A.
4. **Ce qui borne la vente ne dépend pas du code** :
   - la remédiation de sécurité ADR-900/901 (prérequis indépendant et obligatoire) ;
   - l'antivirus ;
   - le planificateur ;
   - Stripe ;
   - le fournisseur de signature ;
   - la relecture juridique (DP-14) ;
   - les logiciels de paie cibles (DP-12).

## Ce que j'attends de vous
- **Valider ou corriger la navigation v2** (`01-navigation.md`).
- **Trancher ce qui conditionne la phase A** : DP-2, DP-4, DP-10, DP-16.
- **Trancher ensuite** :
  - DP-5 (phase D) ;
  - DP-6, DP-11, DP-15 (phase B) ;
  - DP-12, DP-13, DP-14 (phases E et G).
- **Donner le GO de la phase 0** quand vous serez prêt à agir sur les accès. Elle ne bloque pas le travail local.

**Aucun chantier ne démarre sans votre GO, phase par phase.**
