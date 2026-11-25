# 05 — Catalogue des règles et conventions à étudier (Market France d'abord)

> **Tout ce document est [J] sauf mention contraire** : références publiques citées pour orienter l'étude, **à faire
> valider par un juriste** (texte en vigueur sur Légifrance, conventions et avenants étendus) avant toute version
> `validated` dans le moteur. Aucune valeur n'est à saisir sans cette validation (N1). La colonne « Leezr » indique ce
> qui existe aujourd'hui [C].

## 1. Droit commun (Code du travail)
| Domaine | Règle | Valeur de référence (supplétive ou d'ordre public) | Mode (doc 03) | Source | Leezr |
|---|---|---|---|---|---|
| Durée | Durée légale | 35 h / semaine | public_order (seuil HS) | L3121-27 | ✔ `weekly_hours_legal` |
| Durée | Travail effectif (définition) | temps à disposition de l'employeur | — | L3121-1 | — |
| Durée | Max quotidien | 10 h ; jusqu'à 12 h par accord ou dérogation | public_order + dérogation encadrée | L3121-18, L3121-19 | ✔ 10 h (sans dérogation) |
| Durée | Max hebdomadaire absolu | 48 h | public_order | L3121-20 | ✔ |
| Durée | Max hebdomadaire moyen | 44 h sur 12 semaines (46 h par accord) | public_order / branch | L3121-22, L3121-23 | ✘ |
| Durée | Semaine de décompte | lundi 0 h → dimanche 24 h, sauf accord | supplementary | L3121-35 | ✘ (ISO implicite) |
| Pauses | Pause | 20 min dès 6 h de travail | public_order (floor) | L3121-16 | ✔ |
| Repos | Repos quotidien | 11 h consécutives (dérogations encadrées) | public_order | L3131-1 | ✔ |
| Repos | Repos hebdomadaire | 24 h + 11 h ; 6 jours max / semaine | public_order | L3132-1, L3132-2 | ✔ 35 h ; ✘ 6 jours |
| Repos | Repos dominical et dérogations | principe dimanche ; dérogations (permanentes, préfectorales, conventionnelles) | public_order + dérogation | L3132-3, L3132-12, R3132-5 | ✘ |
| HS | Majoration | +25 % 8 premières heures, +50 % au-delà, **à défaut d'accord** ; accord ≥ 10 % | supplementary / floor | L3121-33, L3121-36 | ✘ (taux unique, seuil codé 8 h) |
| HS | Contingent annuel | 220 h à défaut d'accord | supplementary | D3121-24 | ✘ |
| HS | Contrepartie obligatoire en repos (au-delà du contingent) | 50 % (≤ 20 salariés) / 100 % (> 20) | public_order | L3121-30, D3121-23 | ✘ |
| HS | Repos compensateur de remplacement | remplacement de tout ou partie du paiement par du repos (accord ou, à défaut, employeur si pas de délégué) | supplementary | L3121-33, L3121-37 | ✘ |
| Aménagement | Période pluri-hebdomadaire | jusqu'à 1 an par accord ; 4 / 9 semaines par décision unilatérale selon effectif | branch / company | L3121-44, D3121-27 | ✘ |
| Temps partiel | Durée minimale | 24 h (exceptions et accord de branche) | branch_locked | L3123-7, L3123-19 | ✘ |
| Temps partiel | Heures complémentaires | ≤ 1/10 (1/3 par accord) ; +10 % ; +25 % au-delà du 1/10 sauf accord (≥ 10 %) | branch_locked | L3123-20/21, L3123-28/29 | ✘ |
| Forfaits | Forfait heures (semaine, mois, année) | convention individuelle ; HS au-delà du forfait | contract | L3121-56 | ✔ modèle, sans calcul |
| Forfaits | Forfait jours | 218 j / an à défaut ; accord obligatoire ; suivi de charge ; repos | branch / company | L3121-58, L3121-64 | ✔ modèle, sans plafond |
| Nuit | Plage de nuit | 21 h–6 h à défaut ; tout travail entre 0 h et 5 h est de nuit | supplementary | L3122-2, L3122-20 | ✘ (non définie par défaut) |
| Nuit | Travailleur de nuit | 3 h ≥ 2 fois / semaine, ou 270 h / 12 mois (supplétif) | supplementary | L3122-5, L3122-23 | ✘ |
| Nuit | Max travailleur de nuit | 8 h / jour, 40 h / semaine sur 12 semaines (dérogations) | public_order | L3122-6, L3122-7 | ✘ |
| Nuit | Contreparties | repos compensateur obligatoire, majoration éventuelle (accord) | branch / company | L3122-8, L3122-15 | ✘ |
| Fériés | Liste | 11 jours | public_order | L3133-1 | ✔ (P1, 2025–2027) |
| Fériés | 1er mai | chômé, payé ; travaillé : +100 % | public_order | L3133-4, L3133-6 | ✘ |
| Fériés | Autres fériés | chômage et paiement selon accord / usage, ancienneté | branch / company | L3133-3, L3133-3-1 | ✘ |
| Fériés | Alsace-Moselle | Vendredi saint (selon communes), 26 décembre | public_order (local) | L3134-13 | ✘ (exclu P1) |
| Congés | Acquisition | 2,5 jours **ouvrables** / mois (30 ouvrables / an) | public_order | L3141-3 | ⚠ « 25 jours ouvrés » |
| Congés | Période de référence | 1er juin → 31 mai, sauf accord | supplementary | R3141-4, L3141-10 | ✘ (civile) |
| Congés | Maladie | acquisition pendant la maladie (non pro : 2 j ouvrables / mois, 24 max ; report 15 mois) | public_order | L3141-5-1, L3141-19-1 (loi 2024-364) | ✘ |
| Congés | Fractionnement, report, prise | jours de fractionnement ; report selon accord | branch / company | L3141-19, L3141-22 | ⚠ champs non appliqués (`../41`) |
| Absences | Événements familiaux | mariage / PACS 4 j, naissance 3 j, décès (enfant, conjoint, parent…) | floor | L3142-1, L3142-4 | ✘ |
| Absences | Enfant malade, proche aidant, formation, mandats | selon textes | divers | L1225-61, L3142-16… | ✘ |
| Jeunes | Mineurs | 8 h / jour, 35 h / semaine, repos 12 h, nuit interdite (sauf dérogations) | public_order | L3162-1 et s. | ✘ |
| Astreinte | Astreinte / intervention | contrepartie ; intervention = travail effectif | branch / company | L3121-9 | ✘ |

## 2. Transport et prestations logistiques
> **Le JobDomain « Logistique » ne détermine pas la convention** (ADR-799 [C]) : la convention applicable dépend de
> **l'activité principale réelle** de l'entreprise (souvent indiquée par le code APE, qui n'est qu'un indice) [J].
> Le JobDomain peut **suggérer** des candidates ; la Company **confirme** (déjà le cas [O] `o1-cadre-applicable.jpg`).

### 2.1 Conventions candidates à étudier (aucune n'existe dans Leezr [C])
| IDCC | Convention | Pourquoi l'étudier pour « Logistique » | Points à étudier |
|---|---|---|---|
| **0016** | Transports routiers et activités auxiliaires du transport | couvre le transport routier de marchandises, le déménagement et les **prestataires logistiques** (accord dit « logistique » du 30 juin 2004, à vérifier) | classifications (ouvriers, employés, TAM, cadres ; roulants / sédentaires), majorations HS, contingents, nuit, dimanche, jours fériés, primes, congés d'ancienneté |
| 0573 | Commerces de gros | logistique d'entrepôt intégrée à un grossiste | durée, HS, nuit, classifications |
| 2216 | Commerce de détail et de gros à prédominance alimentaire | entrepôts de la grande distribution | idem |
| autres | selon activité principale (industrie, e-commerce…) | à qualifier avec la Company | — |

### 2.2 Personnel roulant (conducteurs) — régime spécifique [J]
| Règle | Référence publique | Remarque |
|---|---|---|
| Temps de service, temps de travail des conducteurs du transport routier de marchandises | Code des transports, partie réglementaire (décret n° 2016-1550, art. R3312-… et D3312-…) | notion de **temps de service** (conduite, travaux annexes, attente) ≠ temps de travail de droit commun |
| Durées d'équivalence (grands routiers / courte distance) | idem | les HS ne commencent pas à 35 h pour certains roulants (ex. majoration à partir de la 44e heure citée par la doctrine pour les grands routiers) |
| Décompte au mois ou au trimestre possible | idem | période de décompte ≠ semaine civile |
| Contingent annuel spécifique (195 h cité pour le roulant marchandises) | doctrine (éd. Tissot), à vérifier | — |
| Taux de majoration fixé par la **branche** (primauté de l'accord de branche, décret 2020) | doctrine (éd. Tissot, Legisocial), à vérifier | exception à la primauté de l'accord d'entreprise |
| Temps de conduite et de repos | Règlement (CE) n° 561/2006 | 9 h / jour (10 h 2 fois / semaine), 56 h / semaine, 90 h / 2 semaines, pause 45 min après 4 h 30, repos journalier et hebdomadaire spécifiques |
| Temps de travail des travailleurs mobiles | Directive 2002/15/CE (transposée) | 48 h moyenne, 60 h max, pauses 30 / 45 min, nuit 10 h max |
| Contrôle | chronotachygraphe | source des temps de conduite (import de fichiers à étudier, hors pointage) |

### 2.3 Personnel sédentaire d'entrepôt (préparateurs, caristes, quai)
Droit commun (§1) + dispositions de la convention retenue (classification, HS, nuit, dimanche, fériés, primes).
Fréquent dans le secteur : travail de nuit et du dimanche, horaires décalés, intérim — ce qui rend prioritaires les
règles de nuit, de dimanche, de jours fériés et d'aménagement pluri-hebdomadaire.

## 3. Ce que la Company peut régler (proposition, à valider) [P][J]
| Thème | Modifiable par la Company ? | Comment |
|---|---|---|
| Tolérance de retard, délais d'alerte | oui | configuration (existe [C]) |
| Plage de nuit | oui, **dans** les bornes légales (contenant 0 h–5 h, 9 h consécutives) | accord ou configuration bornée |
| Taux de majoration HS | **non** sans accord collectif enregistré (≥ 10 %) ; pour le roulant, la branche prime | accord déposé |
| Contingent HS | par accord | accord déposé |
| Durée max quotidienne > 10 h | par accord (dans la limite de 12 h) | accord déposé |
| Repos quotidien < 11 h | uniquement les dérogations prévues | dérogation motivée, jamais par simple réglage |
| Congés : période de référence, fractionnement | par accord | accord déposé |
| Jours fériés chômés (hors 1er mai) | oui (accord / usage) | configuration avec document |

## 4. Sources publiques consultées le 2026-11-25 (orientation, non probantes)
- Article L3121-36 (Légifrance, version en vigueur affichée inchangée depuis 2016) et fiche code.travail.gouv.fr.
- code.travail.gouv.fr, contribution « IDCC 0016 — heures supplémentaires ».
- Éditions Tissot : « Heures supplémentaires dans les transports routiers : primauté de l'accord de branche ».
- Legisocial : « Transport routier : primauté de l'accord de branche en matière d'heures supplémentaires ».
- DREETS Bourgogne-Franche-Comté, guide du personnel roulant (codification R3312-… / D3312-…).
