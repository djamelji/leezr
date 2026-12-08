# ADR-954 — Démarrage légal d'une Company : audit K/A/D/S (AUDIT SEUL, 2026-12-08)

> Demandé par le propriétaire (« les conventions devaient permettre à une Company de démarrer directement ; il y a des choses obsolètes et ce sera compliqué de démarrer »). Mission cadrée avec ChatGPT : inventaire K (garder) / A (automatiser) / D (différer) / S (supprimer), règles disponibles, parcours réel. **Aucune implémentation dans ce document.**

## 1. Mesure réelle (clone `leezr_recipe_cockpit953`, Company logistique FR, IDCC 16 confirmée à l'inscription, 11 salariés)

| Élément | Valeur mesurée |
|---|---|
| Règles de convention (IDCC 16) | **148, toutes `to_review`, 0 validée** |
| Règles du marché FR | **60, toutes `to_review`, 0 validée** |
| Établissements | **0** (aucun créé à l'inscription) |
| Contrats actifs sans régime (`time_basis`) | 9 / 11 |
| sans établissement / catégorie normalisée / catégorie professionnelle / situation de population | 11 / 11 chacun |
| Sous-secteur de convention (`convention_scope`) | non renseigné |
| Types d'absence sans catégorie (→ « politique à confirmer ») | 6 / 6 |
| Rôles avec accès « à confirmer » | 2 modules (core.theme, logistics_shipments) |

**Avant : ≈ 62 confirmations** pour 11 salariés (≈ 5 par fiche × 11 + 6 politiques + 1 accès), plus un texte permanent « aucun contrôle légal appliqué » et 37 dispositions « non vérifiable / non validée » par fiche — **aucune ne change un calcul** tant que les règles ne sont pas validées.

## 2. Inventaire K/A/D/S (source : `RegulatoryContext.php`, `_RegulatoryContextCard.vue`, `PopulationSituation/Inference`, `AbsencePolicyReview`, `PendingModuleAccess`)

| # | Demande | Portée | Déductible ? | Tag | Cible |
|---|---|---|---|---|---|
| 1 | Régime temps plein/partiel | par salarié | oui : heures du contrat vs référence 35 h (déjà proposé) | **A** | fixé à la création du contrat (`CreateContractUseCase` le laisse null) |
| 2 | « Aucun contrôle légal appliqué (règles non validées) » | texte figé | — ; **inexact** : le moteur de planning applique déjà les règles du marché `to_review` en les marquant « à revoir » | **S** | remplacé par un état de couverture honnête, au niveau Company |
| 3 | Classification / coefficient (saisie libre « non vérifiée ») | par salarié | non | **K** (valeur) / **S** (puce « non vérifiée » tant qu'aucune grille n'existe) | demandée une fois, dans le contrat |
| 4 | Catégorie normalisée (« à faire correspondre ») | par salarié | oui si correspondance exacte du libellé | **A** si exacte, **K** sinon | |
| 5 | Établissement « à confirmer » | par salarié | oui quand la Company n'a qu'un établissement | **A** | créer l'établissement principal à l'inscription (adresse du siège) et le rattacher |
| 6 | Compteur « N validées · M à valider » | Company | — | **S** côté Company (action Platform seule) | indicateur unique de couverture |
| 7 | Dispositions de la convention (n) « non validée / non vérifiable » | par salarié | — | **S** côté Company / Platform garde le détail | |
| 8 | Personnel roulant / sédentaire | par salarié | oui : rôle du poste (déjà inféré) | **A** | |
| 9 | Emploi de conduite | par salarié | en partie (intitulé du poste) | **A/K** | demander seulement si l'intitulé est ambigu |
| 10 | Travail de nuit au contrat | par salarié | par le planning, une fois l'historique disponible ; **forcé « à compléter »** même avec une proposition | **D** | ne demander que si des créneaux de nuit existent |
| 11 | Sous-secteur | **Company** (affiché par salarié) | peut-être depuis l'activité / NAF (non câblé) | **K** une fois, par Company | |
| 12 | Territoire | établissement | oui : métropole par défaut du marché / adresse | **A** | |
| 13 | Origine de la convention | Company | — | **K** (ADR-799, déjà fait à l'inscription) | |
| 14 | Référence 35 h « en relecture » | marché | — | **S** côté Company | |
| 15 | 6 politiques d'absence à confirmer | Company | oui : `AbsencePolicyReview::PROPOSALS` contient déjà catégorie et unité ; le seeder ne les écrit pas | **A** (sans inventer d'obligation de justificatif) | voir §3 |
| 16 | Accès « Chauffeur-livreur » à confirmer | Company | non | **K** — sécurité délibérée (ADR-808.1) | une confirmation groupée, hors des décisions quotidiennes |

**Effet de bord constaté :** `PopulationInference::neededDimensions` lit **toutes** les règles, validées ou non. Des règles qui ne seront pas appliquées déclenchent donc des questions « À préciser ».

## 3. Les deux mécanismes demandés par ChatGPT

- **Politiques d'absence : héritage technique, pas une vraie décision.**
  - L'activation du module crée 6 types (`LeaveTypeSeeder`), **sans catégorie**. `AbsencePolicyReview::state` les classe donc « proposées ».
  - Confirmer ne change rien en soi. Ce sont les champs enregistrés avec la confirmation qui comptent :
    - justificatif attendu (`AbsenceFileService::policy`) ;
    - prolongation possible.
  - Tant que rien n'est confirmé, les valeurs par défaut s'appliquent : aucun justificatif, pas de prolongation.
  - Correction proposée : le seeder écrit la catégorie et l'unité déjà présentes dans `PROPOSALS`, ce qui suffit pour que `state()` les tienne pour confirmées. L'obligation de justificatif reste un choix de la Company, accessible dans le type d'absence, **sans tâche dans la boîte de décisions**.
  - La docblock « Nothing is ever written without the Company's confirmation » (ADR-910 R3) devra être amendée par ADR.
- **Accès : garde-fou de sécurité délibéré, pas un héritage.**
  - Les droits d'un rôle préparé (Chauffeur-livreur) ne deviennent effectifs qu'après confirmation du propriétaire (ADR-808.1) : on ne donne pas de droits à des comptes sans accord.
  - À garder, mais en **une seule confirmation groupée « Rôles de l'équipe »**, présentée comme une étape de mise en service et non comme une décision du jour.

## 4. Constat structurel (à ne pas masquer)

- 0 règle validée, côté marché comme côté convention.
- Le moteur de planning et `WorkTimeComplianceChecker` appliquent déjà les 60 règles du marché `to_review`, avec le libellé « à revoir ».
- Les 148 règles IDCC 16 ne s'appliquent pas (`isApplicable` exige `validated`).
- La validation est Platform seule, avec un relecteur juridique désigné, ni proposant ni importateur (`RuleLegalReviewService`).
- **La promesse « démarrer conforme » dépend donc d'une relecture juridique Platform qui n'a pas eu lieu.** C'est une décision du propriétaire (validation juridique), pas un chantier de code.

## 5. Cible mesurable proposée

| | Avant | Après (cible) |
|---|---|---|
| Confirmations pour 11 salariés | ≈ 62 | **≈ 13** : 11 classifications (K), 1 sous-secteur (K, Company), 1 confirmation groupée des rôles (K). La nuit ne se pose que si des créneaux de nuit existent. |
| Questions déclenchées par des règles non validées | oui | **non** |
| Texte « aucun contrôle légal » | sur chaque fiche | **1 état de couverture Company** : contrôles actifs (marché, à revoir), convention en attente de validation Platform, sans fausse garantie |
| Politiques d'absence dans les décisions | 6 | **0** |

## 6. Ordre proposé (sous réserve de l'accord du propriétaire pour 6.4)

1. **S** — Ne plus poser de questions pour des règles non validées. Remplacer le texte figé par un état de couverture Company.
2. **A** — À l'inscription : créer l'établissement principal (territoire par défaut du marché). À la création du contrat : déduire régime et catégorie quand la correspondance est exacte. Seeder : catégorie des types d'absence.
3. **D** — Ne demander le travail de nuit que si le planning contient des créneaux de nuit.
4. **Propriétaire** — Relecture juridique des 60 règles du marché FR (en priorité les essentielles), puis de l'IDCC 16. Sans elle, la promesse « conforme » ne peut pas être tenue.
