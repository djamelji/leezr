# ADR-957 — Dossiers de preuve (règles critiques) — PROPOSITIONS, rien n'est validé

> Préparé par Claude Code à partir de sources publiques, consultées le 2026-12-08. **Aucune valeur n'a été modifiée et aucune règle n'a été validée.** Le relecteur habilité vérifie chaque source sur Légifrance / EUR-Lex et décide (`RuleLegalReviewService`, nom et note obligatoires).
> Légende : ✅ source officielle concordante · ⚠ source secondaire seulement · ❌ écart avec la valeur Leezr.

## E-1 — SMIC horaire (I-1) ❌ les deux valeurs Leezr sont fausses

| Date d'effet | Valeur officielle | Texte | Source | Statut |
|---|---|---|---|---|
| 2026-01-01 | **12,02 €** brut/h (1 823,03 €/mois à 35 h) | Décret n° 2025-1228 du 17 décembre 2025 | [info.gouv.fr](https://www.info.gouv.fr/actualite/le-smic-revalorise-au-1er-janvier-2026), [travail-emploi.gouv.fr](https://travail-emploi.gouv.fr/revalorisation-annuelle-du-smic-au-1er-janvier-2026) | ✅ |
| 2026-06-01 | **12,31 €** brut/h (1 867,02 €/mois) | Revalorisation anticipée (+2,41 %) | [info.gouv.fr](https://www.info.gouv.fr/actualite/le-smic-revalorise-le-1er-juin-2026) | ✅ |
| 2026-12-01 | 12,51 € brut/h (1 897,35 €/mois) | Décret cité « n° 2026-1082 du 25 novembre 2026 » | [kohenavocats.com](https://kohenavocats.com/bulletins-officiels/boss/revalorisation-du-smic-a-compter-du-1er-decembre-2026/), [advizexperts.fr](https://advizexperts.fr/baremes-seuils/smic/) | ⚠ à confirmer au JO |

Valeurs Leezr : `min_wage_hourly_cents` = 11,78 € et `smic_horaire_cents` = 11,47 €, toutes deux au 2026-01-01. **Aucune ne correspond.**
Proposition au relecteur : **une seule règle** (`min_wage_hourly_cents`), trois versions datées (01-01, 06-01, 12-01) ; la paie lit la même règle (suppression du doublon `smic_horaire_cents` ou alias). Mayotte : valeur distincte (9,33 € au 1ᵉʳ janvier, 9,56 € au 1ᵉʳ juin) — à modéliser par territoire, hors périmètre métropole.

## E-2 — Personnel roulant du transport routier de marchandises : régime absent ❌ (bloquant pour le vertical logistique)

Les règles FR R3 (10 h/jour), R4 (48 h/sem.), R6 (repos 11 h) sont appliquées au planning **à tous les salariés**. Or les conducteurs du TRM relèvent d'un régime propre :
- **Temps de service** et régime d'équivalence ; durée quotidienne de temps de service jusqu'à **12 h** ; maximum hebdomadaire **56 h** pour les « grands routiers / longue distance » ; durées de référence (43 h / sem. ou 559 h / trimestre pour les grands routiers) — décret n° 83-40 du 26 janvier 1983, codifié au Code des transports (articles D. 3312-… cités par le ministère). Sources : [ecologie.gouv.fr — temps de travail des conducteurs routiers](https://www.ecologie.gouv.fr/politiques-publiques/temps-travail-conducteurs-routiers-transport-marchandises), [Légifrance — décret 83-40](https://www.legifrance.gouv.fr/loda/id/JORFTEXT000000503264) ⚠ versions consolidées anciennes, à vérifier.
- **Temps de conduite** (règlement (CE) n° 561/2006, modifié par (UE) 2020/1054 et 2024/1258) : 9 h/jour (10 h deux fois par semaine), 90 h sur deux semaines, repos journalier réduit à 9 h au plus trois fois entre deux repos hebdomadaires. Sources : [EUR-Lex — synthèse](https://eur-lex.europa.eu/FR/legal-content/summary/driving-time-and-rest-periods-in-the-road-transport-sector.html) ⚠ vérifier la version consolidée.

Dans Leezr, l'IDCC 16 ne contient **aucune** règle de durée du travail pour le personnel roulant TRM : seulement le repos quotidien (général, déménagement, sanitaire), le repos hebdomadaire (sanitaire) et les primes de nuit.
Conséquence : un planning de chauffeur conforme au temps de service (par ex. 11 h 30 de service) est **signalé comme dépassement**, et inversement les limites de conduite ne sont pas contrôlées. **On ne peut pas vendre « contrôle du planning » à un transporteur aujourd'hui.**
Proposition : population « personnel roulant TRM » (courte / longue distance) + règles temps de service (Code des transports) dans le Market FR ou l'IDCC 16, selon l'arbitrage du relecteur ; les temps de conduite (chronotachygraphe) restent hors périmètre tant que Leezr ne lit pas les données tachygraphe — **à afficher comme limite**.

## E-3 — Minima conventionnels IDCC 16 : grilles anciennes encore présentes ❌

Plusieurs grilles horaires importées datent de 2020-2022 et sont **sous le SMIC 2026** (ex. ouvriers coefficient 120 M : 10,71 €, « Rémunérations conventionnelles 2022 » ; prestations logistiques 2020-2021 à 9,44-10,27 €). Les grilles récentes existent à côté (prestations logistiques au 1ᵉʳ avril 2026 : 12,03 € à 13,14 € ; déménagement au 1ᵉʳ juin). Le relecteur doit valider **seulement les grilles en vigueur** (dates d'effet / de fin), sinon un contrôle des minima lirait une grille périmée. Rappel légal : un minimum conventionnel inférieur au SMIC ne s'applique pas, le SMIC prime.

## E-4 — R2 à R12 (durées, repos, pause, congés)

Les articles cités dans `LEGAL-REVIEW-954.md` (L3121-27, L3121-18/19, L3121-20/21, L3121-22/23, L3131-1, L3132-1/2, L3121-16, L3141-3, R3141-4, L3141-7, L3141-5/5-1) sont les références usuelles ; **manquent** pour les règles 1 à 8 : identifiant LEGIARTI, date d'effet réelle (2000-01-01 = date de remplacement) et extrait (I-3). Point à faire trancher : I-2 (30 jours ouvrables = 25 jours ouvrés seulement pour une semaine de 5 jours ; garder la règle légale en ouvrables et la conversion dans `PaidLeaveRules::toBasis`, qui existe).

## E-5 — Paie : références utilisées sans validation (P0, traité sur DEV — ADR-957.1)

22 références (20 taux, plafond SS, assiette CSG) « indicatif ». Une revue paie distincte doit vérifier les taux et le PASS / PMSS 2026 sur les sources officielles (URSSAF, Agirc-Arrco, BOSS). Tant qu'elle n'a pas eu lieu, **le bulletin officiel et la DSN sont refusés** sur DEV ; le calcul et le bulletin indicatif restent disponibles.
