# LEEZR — AUDIT GLOBAL ET PLAN DIRECTEUR DE FINITION PRODUIT (2026-11-27)

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

**Audit et conception uniquement.**
- Aucun code produit modifié, aucune migration, aucun push.
- Écritures de recette faites sur le seul clone marqué `leezr_audit_fa1`.
- Référence visuelle : `3c6f217a`.

| # | Livrable | Fichier |
|---|---|---|
| 1 | Diagnostic exécutif | ce fichier |
| 2 | Inventaire réel | `02-inventaire.md` (+ `traces/inventaire-modules-routes.json`) |
| 3 | Utilisateurs, permissions, périmètres | `03-utilisateurs.md` |
| 4 | Parcours actuels exécutés | `04-parcours-actuels.md` (+ `traces/e2e-scenarios-fa1.log`) |
| 5 | Parcours cibles | `05-parcours-cibles.md` |
| 6 | Architecture UI/UX cible (et tri de la branche WIP) | `06-architecture-cible.md` |
| 7 | Wireframes fonctionnels | `07-wireframes.md` |
| 8 | Registre des anomalies | `08-registre-anomalies.md` |
| 9 | Fonctionnalités : statut réel | `09-fonctionnalites-statut.md` |
| 10 | **Plan directeur de A à Z** | `10-plan-directeur.md` |
| 11 | Matrice de traçabilité | `11-tracabilite.md` |
| 12 | Registre des décisions | `12-decisions.md` |
| 13 | Critères de commercialisation | `13-criteres-commercialisation.md` |

## 1. Diagnostic exécutif : pourquoi Leezr n'est pas encore un produit fini

### 1.1 Le cœur fonctionne
Sur 89 tests de scénarios joués dans le navigateur sur un clone neuf, **81 réussissent** ; les 8 échecs sont qualifiés
(§ 4.2), et aucun n'est une régression produit prouvée. Les éléments suivants marchent de bout en bout :
- inscription ;
- rôles et permissions effectives ;
- contrats ;
- planning ;
- absences ;
- remplacement ;
- pointage ;
- feuilles de temps (validation groupée) ;
- pré-paie protégée ;
- départ ;
- documents ;
- isolation entre sociétés.

La suite PHPUnit compte **5 234 tests verts**.

### 1.2 Trois causes l'empêchent d'être un produit fini
1. **L'interface présente l'architecture, pas le travail** (fait mesuré).
   - Un module équivaut à un espace : `workforce` porte à lui seul 11 entrées et 20 permissions.
   - Le menu du propriétaire compte 17 entrées sur 2 niveaux, et une barre d'espace répète le menu.
   - **Deux accueils** (Accueil, Vue RH) répondent à la même question.
   - La même information apparaît à plusieurs endroits : décisions, journée, calendrier des absences, emploi dans la
     fiche.
2. **Les permissions sont justes au serveur mais trop larges dans la navigation.**
   - `workforce.view` ouvre seul l'espace Équipe entier, y compris le registre des Contrats.
   - Un salarié reçoit une page de gestion.
   - « Personnaliser » dépend encore du drapeau administratif.
3. **Ce que l'écran promet ne s'exécute pas tout à fait en production** (dépendances externes) :
   - aucun planificateur (détection, échéances, congés) ;
   - aucun antivirus (dépôts de pièces) ;
   - aucune clé Stripe ;
   - signature en mode développement seulement ;
   - **0 règle française relue juridiquement** (37 « à revoir ») ;
   - pas de DSN ni d'export vers un logiciel de paie ;
   - secret SSH exposé, non tourné ;
   - rien poussé depuis 4.2.

**Conclusion** : la finition n'est pas une refonte de plus.
- C'est **une** architecture d'écrans fondée sur trois questions quotidiennes et deux métiers de fond (§ 6).
- C'est aussi un nettoyage des permissions dans la navigation.
- C'est enfin l'**exécution réelle** des dépendances externes.
- L'ordre est donné par le plan (§ 10).

## 2. Réponses aux douze questions
| Question | Réponse courte | Où |
|---|---|---|
| Quelles fonctionnalités Leezr propose-t-il réellement ? | 52 modules, dont 26 Company ; 1 142 routes API ; 117 pages ; liste par domaine | § 2, § 9 |
| Lesquelles sont terminées ? | Celles marquées « Complète » au § 9, toutes prouvées par un parcours navigateur | § 9 |
| Lesquelles ne fonctionnent pas de bout en bout ? | Justificatifs et embauche (antivirus), détection et échéances (planificateur), conformité (règles non relues), paiement (Stripe), signature (fournisseur), DSN et exports de paie, modules « preview » | § 9, § 8 FA-01 à FA-12 |
| Où chaque utilisateur doit-il aller ? | Accueil (aujourd'hui et décisions) · Planning · Personnes · Absences (RH) · Temps & paie · Documents · [Activité] · Réglages ; espace personnel séparé | § 6.2, § 6.3 |
| Pourquoi chaque écran existe-t-il ? | Justification écran par écran ; Vue RH, À décider, Absences, Communication réexaminés | § 6.1 |
| Quelles pages fusionner ou supprimer ? | Vue RH → Accueil ; À décider → onglet de l'Accueil (DP-1) ; calendrier d'Absences → calque du Planning ; Embauches et Contrats → filtre et vue de Personnes ; Préparation de la paie → Temps & paie ; Modules, Facturation, Journal, Automatisations, Intégrations → Réglages ; barre d'espace supprimée | § 6.1 |
| Comment le menu s'adapte-t-il ? | Manifestes et `NavBuilder` (inchangés) ; chaque entrée et chaque bloc selon le module actif, la permission effective et le périmètre ; un groupe vide disparaît ; exemples par profil | § 6.2 |
| Comment réduire les manipulations sans perdre la sécurité ? | Actions sur place (décider, corriger, remplacer, valider en lot) ; même use case serveur, même audit, refus motivés ; mesure dans le navigateur à chaque phase | § 5, § 7 |
| Comment terminer Company, Employee et Platform ? | Phases B, C et D, avec critères de sortie mesurables | § 10 |
| Quelles dépendances empêchent la commercialisation ? | C1 sécurité, C2 déploiement, C8 planificateur, C9 antivirus, C10 paiement, C11 signature, C12 conformité | § 13 |
| Dans quel ordre, sans régression ? | 0 → A → (B → C) et D en parallèle ; E, G et F en continu ; H. Chaque phase commence par une recette visuelle sur la référence | § 10 |
| Quels tests déclarent Leezr terminé ? | Critères C1 à C16 : campagne E2E complète, 20 scénarios à la main, 12 profils, 4 modes visuels, charge, restauration | § 13 |

## 3. Ce qui change par rapport aux propositions précédentes
- **Vue RH** : elle n'est plus une page à garder ni un simple alias. Elle **devient l'Accueil** de qui gère, et l'Accueil
  actuel reste celui de qui ne gère pas.
- **« À décider »** : plus d'entrée de menu (DP-1), mais un onglet de l'Accueil avec le badge.
- **Absences** : la page est recentrée sur la RH ; le calendrier part en calque du Planning ; les types partent dans
  Réglages.
- **Temps & pointages** et **Préparation de la paie** : réunis dans « Temps & paie », fermé aux salariés.
- **Branche WIP** : 10 éléments à reprendre, 4 abandonnés ou remplacés (§ 6.5).
- **Stepper de pré-paie** : rejeté (régression visuelle constatée) ; le guidage tient dans la ligne « Prochaine action
  » existante.

## 4. Couverture et limites (honnêtes)
- **Joué dans ce cycle** : 36 fichiers de specs (89 tests) couvrant 17 des 20 scénarios, l'inventaire par script, les
  états de la base et la matrice de 12 profils (ADR-912).
- **Repris sans nouveau passage** : ADR-910 R0 à R7, ADR-911 (gestes comptés), ADR-912 (validation groupée).
- **Non prouvé dans le navigateur** :
  - scénario 13 (prolongation) ;
  - scénario 18 (prestations d'un indépendant : aucun type d'acte configuré) ;
  - T3, T5 et T6 (repris d'ADR antérieurs) ;
  - changement de société en cours de session.
- **Non fait** : la campagne E2E complète (572 tests) sur la référence ; la mesure de charge de l'Accueil composé.
- **Hypothèse non levée** : A-04 (portail recrue sans champ demandé).
- **Ce dossier ne présente aucun gain comme acquis** : les nombres cibles (menu ≤ 7 entrées, gestes) sont des objectifs
  à mesurer.

## 5. Décisions à prendre
DP-1 à DP-9 (`12-decisions.md`). Les plus structurantes :
- **DP-1** : où vivent les décisions ;
- **DP-3** : règles de congés ;
- **DP-7** : DSN et exports de paie ;
- **DP-8** : second vertical avant la vente ;
- **DP-9** : facturation client avant la vente.

**Aucun chantier ne démarre sans votre GO.**
