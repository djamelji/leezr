# 10 — Plan directeur de finition, de A à Z

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

**Principe** : un seul plan, des phases qui ne se contredisent pas.
- Chaque phase **commence par sa recette visuelle et fonctionnelle** : captures avant et après, sur la référence
  `3c6f217a`.
- Une phase n'est jamais « terminée » sur un test vert seul : son scénario métier doit être vérifié dans le navigateur.
- Aucune phase ne démarre sans votre GO.

## Ordre et dépendances
```
0  Sécurité urgente et base saine ─┐  (actions propriétaire, parallèles)
A  Fondations produit ──────────────┼──> B  Parcours Company ──> C  Employee ──┐
                                    ├──> D  Platform ─────────────────────────┤
E  Exploitation : scheduler, ClamAV, notifications, fournisseurs ──(parallèle)┤
G  Conformité et périmètre commercial : décisions et revue juridique (parallèle)┤
F  Fiabilité et sécurité (continu, et un lot dédié avant H) ───────────────────┤
H  Recette finale et GO / NO-GO ────────────────────────────────────────────<─┘
```
Les phases E et G dépendent de décisions et d'infrastructures externes. Elles démarrent tôt car elles bornent la
commercialisation, pas le développement.

---

## Phase 0 — Sécurité urgente et base saine
- **Objectif** : aucun chantier produit sur une base compromise ou divergente.
- **État** :
  - secret SSH exposé, rotation préparée mais non exécutée (ADR-901) ;
  - barrière de déploiement livrée en local (ADR-900) ;
  - leezr.test n'est pas migré (lots 866 à 912) ;
  - rien n'est poussé.
- **Travaux** :
  - rotation R0 à R9 (vous) ;
  - plan de migration et de synchronisation de leezr.test, puis de DEV (GO distinct) ;
  - point de restauration vérifié ;
  - fusion de `dev` jusqu'à `3c6f217a` sur la branche distante (GO distinct).
- **Dépendances** : vos actions sur les accès.
- **Priorité** : P0.
- **Risque** : couper deux accès à la fois (ordre R0 à R9).
- **Critères de sortie** :
  - ancien secret refusé ;
  - preflight vert sur DEV ;
  - leezr.test au niveau du code ;
  - sauvegarde restaurée à blanc.
- **Livrables** : rapport d'exécution ADR-901, journal de migration.

## Phase A — Fondations produit
- **Objectif** : une architecture d'écrans, une nomenclature et des permissions stables, sur lesquelles toutes les
  phases suivantes s'appuient sans se remettre en cause.
- **État** :
  - la navigation suit les modules (§ 2.4) ;
  - `workforce.view` ouvre tout l'espace Équipe ;
  - la barre d'espace répète le menu ;
  - le vocabulaire « Market » est visible ;
  - le drapeau administratif conditionne encore « Personnaliser » ;
  - deux « accueils » coexistent (Accueil et Vue RH).
- **Travaux** :
  1. **Nomenclature** : glossaire fr/en des termes Company (pays et réglementation, activité, fonctions, régime de
     travail, mode de suivi, fonctionnalités), et invariant « aucun terme interne » étendu aux textes affichés.
  2. **Navigation § 6.2** dans `NavGroupRegistry` et les manifestes :
     - entrées Accueil, Planning, Personnes, Absences, Temps & paie, Documents, [Activité], Réglages ;
     - avatar › Mon espace ;
     - alias de toutes les anciennes adresses ;
     - suppression de la barre d'espace ;
     - invariants « 1 niveau », « aucune barre qui répète le menu », « aucune nouvelle réponse 403 » (crawl
       comparatif par profil).
  3. **Permissions** (sans nouveau système) :
     - registre des contrats derrière `workforce.contracts` ou `workforce_contract.view` ;
     - Communication derrière `announcements_manage` ;
     - Paramètres RH en lecture seulement si une permission de réglage est détenue (décision DP-4) ;
     - « Personnaliser » derrière le catalogue de widgets autorisé ;
     - matrice des profils et tests de périmètre par entrée.
  4. **Hub Réglages** : sections par intention, Fonctionnalités et abonnement (D-UX-2), types d'absence, rôles et
     journal ; un seul chemin canonique par réglage.
  5. **Responsabilité des pages** : la fiche « pourquoi elle existe » (§ 6) devient un test documentaire. Toute page
     sans responsabilité est retirée de la navigation (adresse en alias).
- **Dépendances** : phase 0 pour pousser ; décisions DP-1, DP-2, DP-4.
- **Priorité** : P0 produit.
- **Risques** :
  - régressions E2E (sélecteurs) : on migre les specs dans le même lot ;
  - perte de repères des utilisateurs : note « ce qui a changé ».
- **Scénarios de validation** :
  - crawl comparatif sur 12 profils (menus, adresses, 403) ;
  - captures bureau et mobile, clair et sombre, par rapport à la référence.
- **Critères de sortie** :
  - 0 nouvelle réponse 403 ;
  - 0 page atteignable sans permission ;
  - menu propriétaire à 7 entrées au plus et 1 niveau ;
  - 0 terme interne visible côté Company ;
  - aucune régression visuelle.
- **Livrables** : ADR, invariants, glossaire, captures.

## Phase B — Parcours Company
- **Objectif** : les scénarios 1 à 19 menés de bout en bout dans les écrans cibles, sans retour forcé à l'Accueil.
- **Travaux** (dans l'ordre des dépendances) :
  1. **Accueil « Aujourd'hui »** : composer `DayBoard`, l'alerte « à couvrir », `WorkCenter` et « À surveiller » selon
     les permissions. La Vue RH devient un alias. Onglets À décider et Indicateurs (DP-1).
  2. **Planning** :
     - calque absences (le calendrier d'Absences devient un alias) ;
     - alerte « à couvrir » puis Remplacer (repris du WIP, avec revue visuelle) ;
     - préparation de la semaine pré-remplie par la semaine type ou la précédente.
  3. **Personnes** :
     - filtres « embauches en cours » et « partis » ;
     - vue Contrats ;
     - action Embaucher sur place ;
     - fiche : en-tête de situation (poste, fonctions, contrat, régime, mode de suivi avec sa source, accès), chaque
       information une seule fois ;
     - activités déduites des fonctions (D-UX-4, repris du WIP).
  4. **Absences (RH)** :
     - file des dossiers en première vue ;
     - prolongation et arrêt maladie dans le dossier ;
     - soldes ;
     - types dans Réglages.
  5. **Temps & paie** :
     - Pointages (recherche et correction tracée), Feuilles (validation groupée, livrée) ;
     - Périodes de paie : page restaurée, plus un guidage léger, sans le stepper rejeté ;
     - export, puis exports spécialisés (selon G).
  6. **Documents** : « À vérifier » en tête ; Annonces.
  7. **Activité Logistique** : expéditions inchangées ; Flotte, Suivi et Analytique **retirés du catalogue
     commercial** tant qu'ils sont des coquilles (DP-6).
- **Dépendances** : A ; E pour prouver les justificatifs et les échéances ; G pour la conformité opposable.
- **Priorité** : P0.
- **Risques** :
  - la composition de l'Accueil (performance) : mesurer la charge sur 100 personnes ;
  - le Planning est dense : chaque changement passe une recette visuelle.
- **Validation** :
  - scénarios § 5 rejoués dans le navigateur (clone), avec mesure des gestes ;
  - E2E migrés.
- **Sortie** :
  - les 19 scénarios Company sont « vérifiés » (résultat métier contrôlé) ;
  - chaque gain annoncé est mesuré, jamais estimé.
- **Livrables** : ADR par sous-lot, traces, captures.

## Phase C — Parcours Employee
- **Objectif** : un salarié ou un indépendant fait tout son travail depuis son téléphone, sans jamais voir une page de
  gestion.
- **Travaux** :
  - espace personnel (§ 6.3) ;
  - « Mes feuilles de temps » et redirection hors de la page de gestion (repris du WIP) ;
  - action du jour selon le mode (pointage, déclaration, forfait, prestation) ;
  - navigation basse refaite (D-UX-3), conforme au style Vuexy ;
  - bascule gestion ↔ personnel.
- **Dépendances** : A ; E (notifications, antivirus pour transmettre une pièce).
- **Priorité** : P1.
- **Validation** :
  - 4 profils (pointage, déclaration, forfait, indépendant) ;
  - téléphone, clair et sombre ;
  - action principale visible sans défilement.
- **Sortie** :
  - 0 page de gestion atteignable par un salarié (URL et API) ;
  - parcours 8, 9, 11, 12, 18 côté salarié vérifiés.

## Phase D — Administration Platform (U9)
- **Objectif** : chaque opérateur travaille dans son domaine, avec un tableau de bord utile, sans super-admin.
- **Travaux** :
  - navigation § 6.4 ;
  - cockpit « À traiter » Platform (contrat `DecisionProvider`) ;
  - Marchés en premier niveau ;
  - **découpage de `manage_companies`** en `companies.edit_profile`, `lifecycle`, `subscription`, `payments`,
    `modules` et `data_exports`, migration des rôles sans perte (GO distinct) ;
  - clés techniques repliées, réservées au super-admin.
- **Dépendances** : A (composants communs) ; décision DP-5.
- **Priorité** : P1.
- **Validation** : profils gouvernance, support, finance, relecteur juridique, opérateur clients et super-admin.
- **Sortie** :
  - chaque opérateur a un tableau de bord non vide ;
  - 0 action hors permission ;
  - un Market s'ouvre en 2 clics.

## Phase E — Exploitation, intégrations et automatisations
- **Objectif** : ce qui « existe à l'écran » s'exécute réellement en production.
- **Travaux** :
  - **planificateur** par environnement : détection de présence, échéances de justificatifs, acquisition de congés ;
  - **workers** séparés par environnement ;
  - tableau de santé des tâches planifiées (Platform › Système) ;
  - **ClamAV** sur les serveurs, puis levée de la quarantaine fail-closed vérifiée ;
  - fournisseur de signature réel (sandbox, puis production) ;
  - clés Stripe sandbox, puis production ;
  - notifications : synchronisation des sujets sur chaque environnement ;
  - intégrations et automatisations : un cas d'usage réel testé de bout en bout.
- **Dépendances** : phase 0 ; contrats fournisseurs (vous).
- **Priorité** : P0 pour la commercialisation.
- **Sortie** : chaque tâche planifiée a une dernière exécution de moins de 24 h visible, et un dépôt de pièce réussit
  sur DEV.

## Phase F — Fiabilité et sécurité
- **Objectif** : prouver le cloisonnement, l'intégrité et la tenue en charge.
- **Travaux** :
  - audit RBAC par entrée (12 profils et API) ;
  - isolation entre sociétés sur toutes les nouvelles routes ;
  - tests de concurrence (décisions, lots) ;
  - performance : Accueil et Planning à 100 personnes, pré-paie à 500 lignes ;
  - sauvegardes et restauration vérifiées ;
  - revue des journaux ;
  - SEC-09, SEC-10 et SEC-12 encore ouverts (ADR-838).
- **Sortie** : 0 fuite ; temps de réponse des écrans clés < 1 s au 95ᵉ centile sur le jeu de charge.

## Phase G — Conformité et périmètre commercial
- **Objectif** : savoir exactement ce qui est vendable, avec des limites écrites.
- **Travaux** :
  - revue juridique des 37 règles FR par le relecteur désigné (externe) ;
  - choix des règles de congés ;
  - statut de la DSN : construire, ou exclure de l'offre ;
  - liste des exports de paie à fournir ;
  - modules « preview » retirés de l'offre ;
  - mentions « montants indicatifs » contractuelles ;
  - conditions générales.
- **Dépendances** : vos décisions DP-3, DP-6, DP-7.
- **Sortie** : une grille « vendable / non vendable / limite » signée.

## Phase H — Recette finale
- **Objectif** : déclarer le GO de commercialisation.
- **Travaux** :
  - campagne E2E complète (572 tests) sur un clone neuf, plus les 20 scénarios § 5 rejoués à la main ;
  - recette multi-sociétés (2 activités, 2 établissements, 2 fuseaux) ;
  - contrôle UX (captures 4 modes, a11y axe) ;
  - critères § 13.
- **Sortie** : tous les critères du § 13 sont verts, ou chaque écart est accepté par écrit.
