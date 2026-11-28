# ADR-925 — Lot 2 de l'audit 923 : référentiel légal France

Le référentiel France est alimenté depuis le Code du travail publié par le Ministère du Travail (code.travail.gouv.fr,
texte LEGI avec identifiant Légifrance et date de version), puis soumis à la validation juridique existante.

## Chaîne
source officielle (en direct, ou capture datée) → extraction par article (chaque nombre vient d'un extrait présent mot pour mot
dans l'article) → version datée « à vérifier » (`source = official`, `_legal` : articles, LEGIARTI, URL, extraits, conditions,
exceptions, unité, contrôles) → **validation par le relecteur juridique désigné** (processus existant) → héritage par résolution
à la date (rien de copié) → Planning, Pointage, Pré-paie.

Commande : `markets:law-sync FR [--snapshot=…]` (bloquée si `CONVENTIONS_SYNC_ENABLED` est désactivé ; source officielle
seulement avec `MARKET_LAW_SYNC_ENABLED`). Une version validée n'est jamais modifiée ; un texte modifié (nouvelle version de
l'article) crée une nouvelle version à vérifier ; un texte illisible ou reformulé n'est jamais deviné (`no_match`, `unavailable`).

## Règles (25)
| Règle | Articles | Valeur | Articulation | Contrôle |
|---|---|---|---|---|
| Durée légale | L3121-27 | 35 h | ordre public | décompte (confirmée) |
| Max. quotidien / hebdo | L3121-18 / L3121-20 | 10 h / 48 h | plafond | planning, pointage (confirmées) |
| Moyenne 12 semaines | L3121-22 | 44 h | plafond | planning (**nouvelle**) |
| Pause | L3121-16 | 20 min dès 6 h | plancher | planning, pointage (confirmée) |
| Repos quotidien / hebdo | L3131-1 / L3132-2 | 11 h / 35 h | plancher | planning (confirmées) |
| Jours travaillés / semaine | L3132-1 | 6 | ordre public | planning (**nouvelle**) |
| Heures supplémentaires | L3121-36, L3121-27, L3121-33 | 25 % (36ᵉ–43ᵉ h), 50 % au-delà, plancher 10 % | supplétive (plancher : ordre public) | pré-paie |
| Contingent annuel | D3121-24 | 220 h | supplétive | information |
| Contrepartie obligatoire en repos | L3121-38 | 50 % (≤ 20 salariés) / 100 % | plancher | information |
| Heures complémentaires | L3123-29 | 10 % (≤ 1/10), 25 % (≤ 1/3) | supplétive | pré-paie |
| Plafond heures complémentaires | L3123-28 | 1/10 | supplétive | information |
| Temps partiel minimal | L3123-27 | 24 h | supplétive | information |
| Plage de nuit | L3122-20 (L3122-2) | 21 h – 6 h | réglage société dans les bornes | pointage |
| Travailleur de nuit | L3122-5, L3122-23 | 3 h × 2/sem. ou 270 h / 12 mois | supplétive | information |
| Max. nuit quotidien / moyen | L3122-6 / L3122-7 | 8 h / 40 h sur 12 sem. | plafond | information |
| Majoration de nuit | L3122-8 | **aucune majoration légale** (contrepartie en repos) | supplétive | pré-paie |
| Repos dominical | L3132-3 | dimanche | ordre public | information |
| Majoration du dimanche | L3132-27 | aucune en général ; dimanches du maire : double | supplétive | pré-paie |
| 1er mai chômé | L3133-4 | 1er mai | ordre public | information |
| Majoration des jours fériés | L3133-6 | aucune ; 1er mai travaillé : +100 % | supplétive | pré-paie |
| Forfait jours | L3121-64 | 218 jours | plafond | information |
| Congés payés | L3141-3 | 30 jours ouvrables | — | **retenue** : le référentiel porte 25 jours ouvrés, unités à normaliser (lot 3) |

Pas de règle légale autonome d'**amplitude** (elle découle du repos de 11 h) : rien n'est inventé.

## Priorité loi / accords / conventions (calculs)
- Une disposition conventionnelle **validée** remplace la règle supplétive (jamais sous le plancher légal de 10 % pour les HS).
- Une disposition conventionnelle **non validée** : **taux inconnu** — la loi n'est jamais utilisée à sa place.
- Convention sans disposition trouvée : la loi supplétive s'applique pour les barèmes HS / complémentaires.
- « Aucune majoration » (nuit, dimanche, jours fériés ordinaires) n'est conclusif que **sans convention applicable** ; avec une
  convention, c'est « taux inconnu » (elle peut en prévoir une). Le 1er mai reste payé double (minimum légal).
- Le taux unique du contrat n'est jamais utilisé (tests : contrat à 60 % → tranches 25/50).
- Pré-paie : majoration validée → valorisée ; « aucune » → rien ; inconnue → **à décider** (bloquante, jamais exportée comme définitive).
- Correction du moteur C4 : un barème commençant au-dessus du seuil (IDCC 16 : à partir de la 40ᵉ heure) laissait valoriser
  les heures intermédiaires au taux de la 1ʳᵉ tranche ; elles sont désormais « sans taux, à décider ».
- Temps partiel en décompte C4 : les heures complémentaires sont préparées (l'exclusion historique reste pour l'ancien décompte).

## Héritage et personnalisations
Résolution dynamique à la date : une règle validée s'applique d'elle-même aux sociétés qui n'ont rien personnalisé. Une plage de
nuit propre à la société est conservée ; un réglage moins protecteur qu'un plancher légal validé ne s'applique pas (signalé,
ligne conservée).

## Résultats
- Tests : `Adr925FrenchLegalReferentialTest` (7), `Adr925LegalReferentialPlanningTimeTest` (4).
- Clone `leezr_clone_adr921` : lecture **en direct** du site officiel (17 créées, 7 confirmées, 1 retenue) ; validation **de recette**
  par `rec919-legal` (clone uniquement, pas un avis juridique) ; scénarios : `clone-scenarios.txt`.
- leezr : inchangé (37 règles FR, aucune version officielle, aucune exécution).
