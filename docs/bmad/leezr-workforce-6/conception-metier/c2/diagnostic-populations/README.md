# C2 — Diagnostic : un JobDomain, plusieurs métiers, catégories et régimes (avant C4)

2026-11-25 · lecture du code + preuve sur clone `leezr_audit_diagc2` (`probe.php`). Aucune donnée réelle modifiée,
aucune règle conventionnelle inventée : la convention de la preuve est **fictive** (« FICTIF — test du moteur »,
IDCC `TST1`), ses règles restent « à revoir » (aucune relecture juridique simulée) ; la preuve montre seulement
**quelle règle candidate** chaque moteur retient pour qui.

Cas : société française de transport (company 1), une convention pour toute l'entreprise, quatre salariés —
livreur (horaire, temps plein 35 h, « Ouvrier roulant »), responsable d'exploitation (forfait jours 218, « Cadre »),
responsable RH (horaire 35 h, « Cadre »), salarié à temps partiel (24 h, « Employé »). Disposition fictive réservée
aux « Cadre » (pause minimale 11 min) ; tentative d'une variante pour « Ouvrier roulant » (22 min).

## Résultat de la preuve
| Salarié | Régime lu | Convention (origine) | Règle candidate retenue (temps de travail) | Convention lue par la paie |
|---|---|---|---|---|
| Livreur | horaire · temps plein · 35 h | TST1 (entreprise, confirmée) | **11 (règle « Cadre »)** — non validée | **aucune** |
| Resp. exploitation | forfait jours · 218 j | TST1 (entreprise) | 11 | **aucune** |
| Resp. RH | horaire · temps plein · 35 h | TST1 (entreprise) | 11 | **aucune** |
| Temps partiel | horaire · temps partiel · 24 h | TST1 (entreprise) | **11 (règle « Cadre »)** | **aucune** |
Variante « Ouvrier roulant » à la même date : **refusée** par la clé unique `ccr_unique`.

## 1. Ce qui fonctionne déjà
- **Un seul JobDomain, aucune convention déduite** : la convention vient de la confirmation de l'entreprise (ADR-799),
  jamais du métier ni de l'intitulé du poste ; C2 l'affiche avec son origine.
- **Plusieurs régimes dans une même société** (exigence 4) : horaire temps plein / partiel, forfait jours, forfait
  heures coexistent, chacun au contrat, datés par avenant, lus à la date (C2) ; la paie signale un changement dans la
  période.
- **Catégorie, coefficient, établissement par salarié**, datés, avec origine (C2).
- **Dates d'effet et statut de revue** des règles (C1) : une règle conventionnelle non validée est écartée et le moteur
  dit pourquoi (`discarded: not_validated`).
- **Convention propre à un contrat** possible (C2 : seulement si elle diffère de celle de l'entreprise).
- **Règles légales par territoire** (subdivision de Market via l'établissement).

## 2. Ce qui manque (exigences 1, 2, 3, 5)
| # | Constat | Preuve | Effet |
|---|---|---|---|
| M1 | **La population d'une règle conventionnelle est ignorée.** La colonne `population` existe (ADR-799, déclarée « préparée, non prise en charge ») mais aucun moteur ne la lit : `readConvention` prend la règle la plus récente de la clé, pour tout le monde. | la règle « Cadre » est candidate pour le livreur et le temps partiel | une fois validée, une disposition « cadres » s'appliquerait à tous |
| M2 | **Une seule variante par disposition et par date** : la clé unique ne contient pas la population. | insertion « Ouvrier roulant » refusée | impossible de saisir les dispositions par catégorie d'une même convention |
| M3 | **Deux moteurs, deux conventions.** Temps de travail : contrat, sinon convention de l'entreprise. Paie (`PayrollCalculationEngine`) : **contrat seulement**, et contrat courant (non daté). Avec C2 (vide = « suit l'entreprise »), la paie ne lit aucune convention. | colonne « paie » = aucune | cotisations / avantages conventionnels absents de la paie dès que la convention est celle de l'entreprise |
| M4 | **Catégorie en texte libre** : « Cadre », « cadre », « Cadres » sont trois valeurs ; aucune clé ne permet de rattacher un salarié à une population de règle. Aucune grille de classification (D01 → C7). | — | M1 ne peut pas être corrigé de façon fiable sans clé normalisée |
| M5 | **Annexes** : aucune notion (annexe = périmètre de population + références + dates propres). | — | annexes « personnel roulant », « cadres »… non représentables |
| M6 | **Convention par établissement / activité réelle** : seule l'exception au contrat existe, sans justification exigée ; aucun rattachement de convention à un établissement, aucune notion d'activité de l'établissement. | — | exigence 3 non garantie (une convention différente peut être choisie sans motif) |
| M7 | **Explication incomplète** : la chaîne dit d'où vient une valeur, pas *pourquoi ce salarié* est concerné (population correspondante, annexe). | — | exigence 5 partielle |
| O1 | Observation : un forfait jours créé sans durée garde `weekly_hours = 35` (valeur par défaut du formulaire / du cas d'usage), lue par la paie et le temps. | « Resp. exploitation : 35 h + 218 j » | donnée trompeuse pour C4 |

## 3. Corrections minimales avant C4 (proposées, non réalisées)
1. **Une seule résolution de la convention applicable** (corrige M3) : `ApplicableConvention::for(contrat daté, date)`
   = convention du contrat (exception justifiée) → convention de l'établissement (si M6) → convention confirmée de
   l'entreprise ; utilisée par le moteur temps de travail **et** le moteur de paie, sur le contrat **daté**.
2. **Clé de catégorie normalisée** (prérequis de M1, M4) : `professional_category` reste le libellé ; ajout d'une
   **clé de population** choisie dans une liste de données (catégories de la convention confirmée, publiées par la
   Platform avec leur source ; à défaut, les grandes catégories du Market, publiées comme données) — jamais déduite de
   l'intitulé du poste ni du JobDomain ; reprise : proposée à la RH, confirmée une fois.
3. **Ciblage des règles conventionnelles par population** (M1, M2, M5) : descripteur `population` normalisé
   (catégories, régimes, bases temps plein / partiel ; annexe = référence + population) ; clé unique étendue par une
   empreinte de population (migration additive) ; résolution : règle de la population correspondante la plus précise,
   sinon règle générale ; jamais de règle d'une autre population.
4. **Convention distincte justifiée** (M6) : convention facultative portée par l'**établissement** avec l'activité
   réelle déclarée et une justification ; une exception au contrat exige un motif (tracé) ; rien n'est déduit du
   JobDomain.
5. **Explication par salarié** (M7) : la chaîne de résolution ajoute « population correspondante : Cadre (annexe …) » ou
   « exclue : population Ouvrier roulant », visible dans le panneau « Cadre de travail ».
6. **Forfait jours sans durée hebdomadaire** (O1) : `weekly_hours` vide pour un forfait jours à la création, contrats
   existants signalés (jamais réécrits).
Ordre conseillé : 1 (défaut actif dès qu'une règle de paie sera validée), puis 2 → 3 → 5, puis 4 et 6. Toutes sont
additives ; aucune ne crée de règle conventionnelle : les valeurs restent publiées et validées par la Platform et le
relecteur juridique.
