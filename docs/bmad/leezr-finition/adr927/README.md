# ADR-927 — Lot 4 de l'audit 923 : extraction conventionnelle en contexte (IDCC 16, 2216, 1090, 2683)

## Ce qui change
**Nouveaux extracteurs** (déterministes, chaque valeur fondée sur un extrait vérifié dans l'article, soumission « à vérifier ») :
| Extracteur | Formulation officielle | Valeur |
|---|---|---|
| heures sup. relatives | « 25 % pour les 8 premières heures supplémentaires, et de 50 % pour les suivantes » | tranches relatives à la durée légale (ou équivalente) |
| heures sup. par plages | « de 36 heures à 43 heures : majorées à 25 % ; de 44 heures à 48 heures : majorées à 50 % » | tranches absolues, borne haute conservée |
| contreparties de nuit | majoration de nuit (plage), travail exceptionnel de nuit, « contrepartie pécuniaire ou sous forme de repos … 20 % », repos ambulanciers 15 % | taux + **forme** (paiement / repos / au choix) + plage + condition |
| plage de nuit conventionnelle | « Est considéré comme travail de nuit tout travail effectué dans la période de 21 heures à 6 heures » (jamais une phrase qui ne fait que citer la loi) | `night_work_start/end` |
| congés d'ancienneté | « 1 jour après 10 ans … 3 jours après 20 ans », prorata, avant l'arrondi | paliers, au 31 mai |

**Contexte d'application** (dimensions de population, sélection par le moteur existant `ConventionPopulation`) :
catégorie (existant) · **personnel roulant / sédentaire** · **sous-secteur** (titre du texte : prestations logistiques, déménagement,
transport sanitaire, fonds et valeurs, voyageurs, marchandises ; libellé entre parenthèses non chiffré, ex. un département) ·
**territoire** (La Réunion, Martinique, Guadeloupe, Guyane, Mayotte : `FR-RE`…) · **clause de nuit du contrat** (aucune / contractuelle) ·
modèle de travail / temps partiel (titre « Forfait annuel en jours », « temps partiel »). Une dimension inconnue pour la personne
rend la disposition « non vérifiable » (jamais appliquée par défaut, jamais remplacée par la loi).

**Moteurs existants** :
- le filtre de sous-secteur est désormais le **même** pour le moteur de règles, le décompte et les paramètres conventionnels (il n'était appliqué qu'aux derniers) ;
- barème relatif calculé sur la durée légale validée ; disposition non vérifiable ou en conflit = taux inconnu ;
- contrepartie de nuit : valorisée seulement si elle est **payée**, sur la **même plage** que la nuit mesurée et sans condition de continuité invérifiable ; sinon « à décider » avec la raison (`counterpart_form_rest`, `counterpart_form_pay_or_rest`, `premium_window_differs`, `continuity_unverifiable`) ;
- congés d'ancienneté ajoutés à la clôture de la période (prorata, avant l'arrondi légal), écriture tracée.

**Ré-extraction** (`ProvisionExtractionService::reextract`) : relit les articles ; une proposition non validée que plus aucun article ne
propose telle quelle est close (elle n'a jamais pu s'appliquer) ; une disposition validée n'est jamais modifiée (signalée) ;
deux textes de même date qui divergent : la première lecture est gardée, l'autre consignée `held_conflicting_text` ; idempotente.

**Défauts corrigés révélés par les vrais textes** : « 2,5 jours ouvrables » lu 5 (1090) ; repos de 12 h des forfaits jours appliqué à
tous (2216) ; repos de 36 h de Meurthe-et-Moselle appliqué partout (1090) ; barème « 36–43 h » du transport sanitaire **de La Réunion**
qui se serait appliqué à toute la convention 16 ; une disposition validée réécrite en boucle par deux textes concurrents.

## Couverture réelle (clone, articles en vigueur)
| IDCC | Avant (familles) | Après | Nouveautés |
|---|---|---|---|
| 16 (2 939 art.) | HS 1, nuit 0 | HS 2, nuit 3 | barème La Réunion sanitaire (territoire + sous-secteur), contrepartie nuit 20 % (paiement ou repos), repos 15 % ambulanciers ; repos/pauses rattachés à leur sous-secteur |
| 2216 (1 007) | congés 0 | congés 1 | jours d'ancienneté ; repos 12 h limité aux forfaits jours |
| 1090 (3 453) | HS 0, nuit 0 | HS 2, nuit 7 | 25/50 % relatif, plage 21 h–6 h, nuit exceptionnelle +50 % (clause « aucune nuit »), +15 % 22 h–6 h (ancien texte) ; congés 2,5 j corrigé ; 3 textes divergents consignés |
| 2683 (159) | — | — | aucune HS ni nuit dans le texte ; 1 divergence consignée |

## Limites
- Classifications 2216 / 1090 : renvoient au répertoire national (RNQSA) ou à des textes sans grille — non extraites.
- IDCC 16 : la contrepartie nuit 20 % provient d'un texte « ARTT » sans sous-secteur identifiable (population générale) ; elle reste « à décider » (forme au choix). Durées d'équivalence des roulants (décret) non extraites ; l'article 12 « 39 h » reste à revoir par le juriste.
- La clause de nuit, le groupe roulant / sédentaire et le territoire doivent être **déclarés** (contrat `metadata.population`, établissement `subdivision_key`) : sans déclaration, « non vérifiable ». Aucune interface de saisie dans ce lot.
- Le sous-secteur « transport de marchandises / voyageurs / sanitaire / fonds » n'est appliqué qu'aux sociétés qui le déclarent comme sous-secteur.

## Tests et recette
- `Adr927ConventionExtractionTest` (8) ; non-régression ADR-922/925/926.
- Clone : ré-extraction des 4 conventions (`clone-results.txt`), validation **de recette** de 1090 (nuit, HS) puis paie C4 réelle : clause « aucune nuit » → +50 % payé ; clause non déclarée → à décider ; travailleur de nuit → taux inconnu (bloquant).
- leezr : inchangé.
