# C2.1 — Contexte conventionnel : populations, convention applicable unique (avant C4)

GO du 2026-11-25. Priorité : une disposition destinée à une population ne s'applique **jamais** à une autre.
Clone et local uniquement ; une migration (`2026_12_31_000007_c21_convention_populations`) **en attente de GO** ;
C4 non commencé. Toutes les conventions et valeurs de la recette sont **FICTIVES** (« FICTIF — test du moteur »).

## 1. Résolution conventionnelle unique et datée
`ApplicableConvention::resolve(company, contrat daté)` — commune au moteur temps de travail (`WorkforceRuleResolver`) et
à la pré-paie / paie (`ComputePayrollUseCase` fige la convention et la population dans l'instantané de ligne ;
`PayrollCalculationEngine` les relit) : **exception motivée du contrat** → **convention de l'établissement** (activité
réelle + justification) → **convention confirmée par l'entreprise**. Jamais le JobDomain, jamais l'intitulé du poste.
Corrige le défaut du diagnostic C2 (la paie ne lisait aucune convention quand c'était celle de l'entreprise).

## 2. Populations conventionnelles
- Dimensions (fermées) : **catégorie normalisée**, **mode de décompte** (horaire, forfait jours, forfait heures),
  **temps plein / partiel** ; **annexe** (libellé) ; dates d'effet par variante.
- Clé canonique `population_key` dérivée (jamais saisie) ; la clé unique l'inclut → **plusieurs variantes d'une même
  disposition à la même date**.
- Résolution déterministe (`ConventionPopulation::select`) : variante **concernée** si toutes ses dimensions
  correspondent, **exclue** dès qu'une ne correspond pas, **non vérifiable** si une dimension est inconnue pour le
  salarié ; la plus précise l'emporte ; égalité de précision avec valeurs différentes = **conflit** (rien d'appliqué) ;
  une variante non vérifiable plus précise que la gagnante **bloque** (une population inconnue n'applique jamais
  silencieusement une disposition). Forfait : temps plein / partiel « sans objet » → une disposition « temps partiel »
  l'**exclut**.
- C1 respecté : la variante retenue ne s'applique que **validée** par le relecteur juridique.

## 3. Contrats, établissements, Platform
- Catégories historiques en texte libre **conservées** ; correspondance avec une **catégorie normalisée** (données
  publiées par la Platform avec source, par convention ou par Market) : proposée quand le libellé correspond, confirmée
  par la RH une fois (auditée), modifiable ensuite par avenant.
- Exception de convention au contrat : **motif obligatoire** (création, avenant), affiché et audité ; convention
  d'établissement : **activité réelle + justification** obligatoires.
- Forfait jours : **plus de 35 h artificielles** (défaut prouvé sur le contrat n°552 créé par le formulaire en C2 :
  le formulaire envoyait 35, le contrôleur imposait 35, la colonne valait 35 par défaut ; `weekly_hours` devient
  facultatif, vide pour un forfait jours ; la paie garde son repli historique de 35 h → C4).
- Platform › Référentiels › Conventions : catégories publiées, population et annexe de chaque règle.

## 4. Recette navigateur (clone `leezr_audit_c21`, `scenarios/c21-recipe.mjs`, journaux `c21-*-log.json`, `captures/`)
| Étape | Résultat |
|---|---|
| Platform (gov-mgr) | 3 catégories publiées pour la convention FICTIF Transport (Personnel roulant, Cadre, Employé) |
| Établissements | « Siège Paris » ; « Dépôt Réunion » avec convention FICTIF Entreposage, activité réelle et justification |
| Livreur (horaire 35 h) | « Chauffeur livreur » → Personnel roulant ; pause min **45** (variante roulants) retenue, variante cadres **exclue** ; annexe roulants concernée ; prévoyance cadre **non concerné** |
| Resp. exploitation (forfait jours 218) | durée hebdomadaire **vide** ; « Cadre » proposé depuis le libellé ; pause max **conflit** (cadre 50 / forfait 60) ; pause rémunérée « temps partiel » **non concerné** |
| Resp. RH (horaire 35 h) | « Responsable RH » sans correspondance → toutes les dispositions catégorielles **non vérifiables**, rien d'appliqué ; correspondance « Cadre » confirmée dans le panneau → variantes cadres retenues |
| Temps partiel 24 h | « Employé » proposé ; pause rémunérée « temps partiel » concernée |
| Exception de convention | refusée sans motif (le formulaire ne l'envoie plus) ; acceptée avec motif, affiché « propre au contrat (exception motivée) » |
| Convention d'établissement | salarié du Dépôt : FICTIF Entreposage, origine établissement, activité et justification affichées |
| Mobile (iPhone 390 px) | panneau lisible, aucun débordement |
Aucune disposition n'est « appliquée » dans la recette : toutes restent non validées (aucune relecture juridique
simulée) ; le chemin « validée → appliquée à sa seule population » est prouvé par les tests (`C21ConventionPopulationTest`).

## 5. Cohérence contrat → planning → temps → pré-paie (`scenarios/c21-coherence.php`, `c21-coherence-log.json`)
Livreur et responsable d'exploitation, novembre : même convention (entreprise) et même population lues par le moteur
de planning / temps (durée quotidienne : variante roulants retenue, non validée → valeur légale) et figées dans la paie ;
prévoyance cadre : **exclue** pour le livreur, **non validée** pour le cadre. Salarié du dépôt : convention de
l'établissement pour les deux moteurs.

## 6. Diagnostics complémentaires
Voir `diagnostics/README.md` (A fonctions complémentaires, B modes de suivi, C conformité du planning — reproduite :
8 jours consécutifs publiés sans blocage).
