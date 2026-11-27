# 8 — Registre des anomalies et incohérences

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

**Gravité**
- **P0** : empêche la commercialisation, ou expose des données.
- **P1** : erreur métier, ou blocage d'un usage quotidien.
- **P2** : confusion, ou perte de temps récurrente.
- **P3** : finition.

**Nature des constats**
- **F** : fait vérifié (preuve citée).
- **H** : hypothèse.
- **R** : recommandation.

Les anomalies GA-01 à GA-39 (ADR-910) sont closes sauf GA-11 (antivirus) et GA-15 (règles FR) ; elles sont reprises
ci-dessous. Les anomalies UX-01 à UX-28 (ADR-911) non traitées sont reprises sous leur nouvelle référence.

| Réf. | Gr. | Nature | Constat | Preuve | Phase |
|---|---|---|---|---|---|
| FA-01 | P0 | F | **0 règle française relue juridiquement** : 37 règles « à revoir ». La conformité du planning, le forfait jours et les congés ne sont pas opposables | `market_rule_sets` (clone) ; GA-15 | G |
| FA-02 | P0 | F | **Aucun planificateur en production** : détection de présence, échéances de justificatifs et acquisition des congés ne s'exécutent pas hors du poste local | bandeau « détection inactive » ; déploiement 2026-11-08 | E |
| FA-03 | P0 | F | **Antivirus absent** : tout dépôt de pièce (recrue, justificatif, salarié) part en quarantaine fail-closed sur un serveur sans ClamAV | GA-11 ; D-8 | E |
| FA-04 | P0 | F | **Paiement en ligne impossible** : clés Stripe absentes (même sandbox) ; facturation V2 désactivée par drapeaux | ADR-737, ADR-632 | E, G |
| FA-05 | P0 | F | **Secret SSH exposé, non tourné** ; barrière de déploiement non déployée | ADR-901, ADR-900 | 0 |
| FA-06 | P1 | F | `workforce.view` ouvre seul tout l'espace Équipe, **y compris le registre des Contrats** et Communication, à un profil « planning seul » ou « paie en lecture » | menus mesurés, § 2.4 | A |
| FA-07 | P1 | F | Un **salarié** reçoit « Temps & pointages », une page de gestion (« vos employés », « Générer une feuille ») | matrice ADR-912 ; UX-02 | A, C |
| FA-08 | P1 | F | **Deux accueils concurrents** : Accueil (bande équipe, À traiter) et Vue RH (même bande, même liste) | captures `visual-restore` | A, B |
| FA-09 | P1 | F | Opérateurs Platform **sans tableau de bord** ; `manage_companies` couvre fiche, suspension, abonnement, paiements, modules et exports | crawl ADR-912 ; `routes/platform.php` | D |
| FA-10 | P1 | F | Signature électronique en **mode développement seulement**, aucun niveau qualifié | ADR-765 | E, G |
| FA-11 | P1 | F | **DSN non opérationnelle**, aucun export vers un logiciel de paie ; les montants restent indicatifs | tables DSN vides ; R1.1 | G (DP-7) |
| FA-12 | P1 | F | Règles de congés non tranchées (ouvrables / ouvrés) ; clôture `--apply` interdite sur leezr | ADR-910 phase 2 | G (DP-3) |
| FA-13 | P2 | F | Menu propriétaire de **17 entrées sur 2 niveaux** et **barre d'espace** qui répète le menu (Planning · Temps · Absences · Mon activité) | § 2.4 ; UX-06 | A |
| FA-14 | P2 | F | « Réglages » visible pour presque tous les profils de gestion : Paramètres RH lisibles avec `workforce.view` | matrice ; ADR-840 | A (DP-4) |
| FA-15 | P2 | F | **Vocabulaire interne** affiché côté Company : 26 textes « Market », « JobDomain », clés de règle dans les messages (`daily_rest_min_hours`) | scan fr.json ; message `adr799` | A |
| FA-16 | P2 | F | La fiche répète l'emploi et le suivi du temps dans 3 onglets, sous 2 libellés ; poste, fonctions et activités sont mélangés | UX-10 (toujours vrai sur la référence) | B |
| FA-17 | P2 | F | Complétude saturée : « 60 dossiers incomplets » comptés sur des champs facultatifs pour l'usage | UX-15 | B |
| FA-18 | P2 | F | Embauche : « Ajouter » propose 2 modes puis **change de page** ; 26 éléments à décider d'un coup | UX-26 | B |
| FA-19 | P2 | F | Planning surchargé (451 boutons, 5 points de départ) ; calendrier d'Absences en double du calque | UX-14 | B |
| FA-20 | P2 | F | « Communication & reporting » mélange annonces et tableau de reporting | UX-25 | A |
| FA-21 | P2 | F | Les compteurs du catalogue de modules ne s'additionnent pas | UX-19 | A |
| FA-22 | P2 | F | Modules Flotte, Suivi et Analytique en « preview » : coquilles sans écran ni permission | inventaire § 2.2 | G (DP-6) |
| FA-23 | P2 | F | « Personnaliser » l'Accueil est conditionné au **drapeau administratif** du rôle, pas à une permission | `CompanyHome.vue` ; `manage-structure` | A |
| FA-24 | P3 | F | Spec E2E rendue obsolète par ADR-912 (bouton unique « Absence ») | A-02 | A (dette de tests) |
| FA-25 | P3 | F | Specs `adr799` obsolètes (nombre d'onglets, casse d'un message) | A-03 | A |
| FA-26 | P3 | H | Portail recrue sans champ demandé dans le clone : configuration de recette absente, ou régression | A-04 | B (à confirmer) |
| FA-27 | P3 | F | Campagne E2E complète non jouée sur la référence (236 / 572 au dernier passage) | — | H |
| FA-28 | P2 | F | Le changement de société en cours de session n'a pas été revérifié pour le badge « À décider » | — | F |
| FA-29 | P2 | F | Scénarios 13 (prolongation) et 18 (prestations) sans preuve navigateur | § 4 | B |
| FA-30 | P2 | F | Second vertical (`beta-services`) déclaré, sans parcours prouvé | § 9.3 | G (DP-8) |
