# Workforce 6.0 · 15 — Synthèse consolidée (2026-11-23)

## La cible

**Un SIRH complet, aussi agréable que TramitApp, mais profondément intégré à Leezr :**

- collaboratif et temps réel ;
- sans ressaisie ;
- configurable sans expertise ;
- ouvert sur les logiciels externes dans les deux sens ;
- assisté par une IA qui prépare et n'impose pas.

**La complexité appartient à l'architecture, pas aux écrans.**

## Ce que la consolidation ajoute

| Sujet | Constat vérifié | Décision intégrée | Document |
|---|---|---|---|
| **Source unique** | Sur `employee-2` (base locale), la Vue d'ensemble lit les sources canoniques : poste Livreur, service DPD, CDI 35 h, 3 800 €. L'onglet Informations affiche **en plus** les champs libres `job_title`, `contract_type` et `hire_date` du catalogue. La règle « un seul éditeur » (ADR-823) ne couvre pas les colonnes canoniques. | Liaison `canonical` sur ces champs : **projection en lecture seule** quand Workforce est actif, aucun second stockage ; réconciliation réversible des valeurs historiques, ambiguïtés soumises à arbitrage | [19](19-employee-single-source-of-truth.md) |
| **Contrat et avenants** | Contrat principal unique (`is_current`, non-chevauchement), rémunération datée ; **avenants reportés** depuis ADR-574 | Un seul nouvel objet (avenant), daté, signé, jamais rétroactif ; `ContractSituation::at(date)` ; unicité en base ; contrat signé immuable | [20](20-contracts-amendments.md) |
| **Pointage configurable** | Moteur de pointage unique, résolveur de règles de temps avec plancher légal ; **aucun mode de suivi** aujourd'hui | Trois modes (horaire, journalier, sans pointage individuel avec mécanisme de substitution) ; héritage Market → Company → poste → collaborateur, daté et sourcé ; compatibilité avec le contrat ; jamais de réécriture de l'historique | [21](21-time-attendance-policies.md) |
| **Géolocalisation** | Inexistante | Désactivée par défaut, conditionnelle ou requise avec justification, position ponctuelle, conservation courte, accès journalisé | [21](21-time-attendance-policies.md) §7 |
| **Simplicité** | Réglages répartis entre plusieurs écrans | Trois niveaux (simple, intermédiaire, avancé) ; **un réglage = un éditeur** ; menu compact confronté aux manifestes | [22](22-company-configuration-simplicity.md) |
| **Temps réel** | SSE et polling, **désactivé sur DEV** | Confirmé comme socle (phase 2) ; fusion par champ seulement si elle est sûre ; pas d'activation sur DEV avant validation de l'infrastructure ; revalidation serveur systématique | [04](04-collaboration-realtime.md) |
| **Paie** | Moteur de cotisations et DSN internes | **Aucune désactivation** avant une décision produit (D-4) ; un PDF importé n'est pas un bulletin certifié | [09](09-payroll-and-leave-funds.md) |

## Livrables demandés

| Livrable | Emplacement |
|---|---|
| Matrice des sources canoniques RH | [19](19-employee-single-source-of-truth.md) §2 |
| Matrice des règles d'héritage du pointage | [21](21-time-attendance-policies.md) §4 |
| Exemple de changement de rôle (poste) | [21](21-time-attendance-policies.md) §6 |
| Exemple d'avenant modifiant le temps de travail | [20](20-contracts-amendments.md) §3 |
| Deux RH modifiant une même fiche | [19](19-employee-single-source-of-truth.md) §5 |
| Pointage géolocalisé | [21](21-time-attendance-policies.md) §7 |
| Comparaison existant / à développer | [14](14-roadmap.md) §3 |
| Roadmap consolidée (phases 0 à 7, avec fonctions, réutilisation, modifications, migrations, risques, effort, tests, acceptation et valeur) | [14](14-roadmap.md) §1-2 |
| Wireframe : fiche collaborateur unifiée | [22](22-company-configuration-simplicity.md) §4 |
| Wireframe : contrat principal, avenants, historique | [20](20-contracts-amendments.md) §4 |
| Wireframe : réglages Company, poste, collaborateur | [21](21-time-attendance-policies.md) §8 |
| Correctif SSRF autonome (prêt, non implémenté) | [18](18-ssrf-fix-plan.md) |
| Décisions D-1 à D-13, avec recommandation, justification, impacts, risques | [14](14-roadmap.md) §4 |

## Trajectoire

| Phase | Contenu | Effort |
|---|---|---|
| 0 | Sécurité SSRF (GO distinct) | S |
| 1 | Cohérence RH : source unique, contrat principal, avenants, historique | M |
| 2 | Socle vivant (preuve à deux navigateurs réels) | L |
| 3 · 4 · 5 | Expérience (planning, cockpit, validations) · temps et pointage · plateforme ouverte, en parallèle selon les dépendances | M · M · L |
| 6 | IA opérationnelle + MCP | M |
| 7 | Notes de frais, communications probantes, reporting, connecteurs partenaires | L |

## Consolidation UX/UI et gouvernance Platform (2026-11-23)

| Sujet | Résultat | Document |
|---|---|---|
| Direction UX/UI | Trois expériences (Platform V35, Company V22, Employee mobile d'abord) sur la bibliothèque Leezr 5.0 existante : **aucun nouveau design system**, trois composants métier seulement (`LiveIndicator`, `ConflictResolver`, `OriginBadge`) ; cinq parcours quotidiens avec leur nombre de gestes ; états temps réel ; accessibilité ; critères d'acceptation | [23](23-ux-ui-product-guidelines.md) |
| Wireframes Company et Employee | W1 Planning · W2 Vue RH · W3 Fiche · W4 Suivi du temps · W5 Intégrations · W6 Accueil mobile · W7 Pointage et planning · W8 Demandes et documents | [23](23-ux-ui-product-guidelines.md) §7-8 |
| Gouvernance Platform | Une résolution unique Market → JobDomain → Company → poste → salarié, avec l'origine affichée côté Company ; inventaire : **2 nouvelles pages** (Référentiels Workforce, Intégrations), **1 onglet** (règles Market, déjà datées mais sans éditeur), des sections dans 4 pages existantes (Modules, IA, Messagerie, Opérations › Supervision, qui expose déjà statut, métriques, connexions et coupure d'urgence du temps réel) | [24](24-platform-workforce-governance.md) §1-2 |
| Matrice Platform / Company / Employee | 18 fonctions : qui configure, utilise, valide, supervise, voit ; modules et droits ; événements | [24](24-platform-workforce-governance.md) §3 |
| RBAC Platform par action | Consulter, configurer, publier, superviser, révoquer ; publication séparée ; opérateur intégrations ≠ conformité ≠ offres ; nouveaux droits proposés à aucun rôle historique | [24](24-platform-workforce-governance.md) §4 |
| Versionnement et parcours | Brouillon → impact → simulation → approbation → publication datée, jamais rétroactive ; parcours module, règle Market, connecteur, incident temps réel ; wireframes W9 à W12 | [24](24-platform-workforce-governance.md) §5-7 |
| Feuille de route | Impacts Platform, Company et Employee, composants, dépendances et recette UX ajoutés à **chaque phase** (même feuille de route) | [14](14-roadmap.md) §2 bis |

## Décisions

**Tranchées par le propriétaire** :

- **D-13** : le poste métier porte la politique de pointage, le RBAC l'accès.
- **D-11** : géolocalisation désactivée par défaut, conditionnelle, requise seulement si justifiée. Seules les valeurs de conservation restent à valider par Market.

**Décisions techniques tranchées dans le plan** : D-1, D-2, D-3, D-5, D-6, D-7, D-12, D-15 ([14](14-roadmap.md) §4).

**Les décisions qui te reviennent encore :**

1. **D-4 (produit et juridique)** : moteur de cotisations et DSN internes. Je recommande de les geler pour les nouvelles Companies, de les requalifier en pré-paie, puis de décider du retrait après inventaire. Rien n'est désactivé d'ici là.
2. **D-9 (commercial et juridique)** : WhatsApp Business activable et facturé à l'usage ; Telegram désactivé par défaut.
3. **D-10 (juridique et commercial)** : IA désactivée par défaut, fournisseurs autorisés par Market, MCP en lecture et brouillon seulement.
4. **D-14 (produit et commercial)** : le portail salarié en application web installable (PWA) d'abord, applications natives réévaluées après la phase 4.

**Non bloquant** : D-8 (offres et prix) et Q-2 (pilote de paie), avant la phase 7.

**GO attendus séparément** :

- implémenter puis déployer la **phase 0** (SSRF) ;
- démarrer la **phase 1**.
