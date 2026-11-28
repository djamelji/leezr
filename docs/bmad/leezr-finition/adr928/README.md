# ADR-928 — Lot 5 de l'audit 923 : règles opérationnelles dans Planning, Pointage, Contrats, Congés et Pré-paie

## Contrôles opérationnels (moteurs existants, règles validées seulement)
| Domaine | Contrôle | Effet |
|---|---|---|
| Planning | travailleur de nuit (clause déclarée) au-delà de la durée quotidienne maximale (L3122-6) | avertissement |
| Planning | travail le dimanche (repos dominical L3132-3) | avertissement (dérogations possibles) |
| Planning | travail le 1er mai (L3133-4) | avertissement |
| Contrats + avenants | salaire ≥ minimum conventionnel du coefficient **et** SMIC validé | refus |
| Contrats + avenants | temps partiel < durée minimale validée sans motif écrit | refus (motif conservé au contrat) |
| Contrats + avenants | forfait jours > plafond validé (218) | refus |
| Fin de collaboration | préavis = max(convention validée, minimum légal L1234-1 pour un licenciement) ; fin antérieure sans décision (faute grave, dispense payée, accord) | refus ; préavis et décision conservés |
| Pré-paie | contingent annuel (cumul de l'année) et contrepartie obligatoire en repos (taux validé selon l'effectif) | information, aucun montant |
| Pré-paie | contrepartie conventionnelle de nuit **en repos** | repos dû (minutes), aucun montant, non bloquant |
| Décompte | régime d'équivalence (règle du Marché validée, limitée à des conventions) : seuil = durée équivalente pour la population couverte ; barème légal 25/50 % décalé « au-delà de la durée équivalente » | heures sup. exactes ; emploi de conduite inconnu → heures au-delà de 35 h à décider, pour ce salarié seulement |
| Décompte | seuil inconnu : les heures au-delà de la durée légale validée sont mises de côté (à décider), plus jamais comptées comme normales ; un temps plein n'est jamais lu comme temps partiel sous équivalence | correctifs |

Amplitude : aucune règle légale autonome (découle du repos quotidien validé, déjà contrôlé). Les amplitudes conventionnelles (IDCC 16) ne sont pas extraites.

## Logistique : qui est la personne pour la convention
`PopulationInference` (noyau) déduit, sans jamais deviner :
- **roulant** si la fonction nomme un métier de conduite ; **sédentaire** si la fonction est un emploi non roulant de la classification de la convention ;
- **grand routier / courte distance** si le titre le dit ;
- la clause de nuit est **proposée** d'après le planning (≥ 3 h de nuit au moins deux fois par semaine sur 4 semaines), jamais appliquée avant confirmation ;
- sous-secteur et territoire : réglage de l'entreprise / de l'établissement.

Une question n'est posée que si une disposition applicable **peut concerner** la personne d'après ce qui est déjà connu (ex. une règle ambulanciers ne pose aucune question à une société logistique). Réponse : une confirmation dans la carte existante « Cadre de travail » de la fiche (audité) ; sous-secteur et territoire : indiqué où le déclarer (Paramètres RH › Convention, établissement).

## Données encore manquantes
- **Durées d'équivalence** (Code des transports) : source officielle non capturable ici (Légifrance refuse l'accès automatisé) — mécanisme prêt (`weekly_hours_equivalence`, régimes par convention / roulant / emploi), valeurs à saisir et valider par le juriste ; sur le clone : valeurs **de recette** marquées comme telles.
- Clause de nuit, roulant/sédentaire non déductibles : à confirmer par la RH (seulement quand nécessaire).
- Amplitudes conventionnelles, durées maximales des roulants, préavis de démission non extraits ; préavis < 6 mois d'ancienneté (usage) non contrôlé.
- 40 h en moyenne sur 12 semaines des travailleurs de nuit : non contrôlé (seule la limite quotidienne l'est).

## Tests et recette
- `Adr928OperationalControlsTest` (6) : conducteur / sédentaire, équivalence et 25/50 %, travailleur de nuit / dimanche / 1er mai, forfait jours, temps partiel, avenant salarial, préavis, contingent et repos dus.
- Clone : société 1 (IDCC 16), chauffeur déduit roulant (seuil 39 h), livreur à préciser puis confirmé, préparateur déduit sédentaire ; captures ordinateur et téléphone (`captures/`), dialogue de fin de collaboration avec préavis.
- leezr : inchangé.
