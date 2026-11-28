# ADR-926 — Lot 3 de l'audit 923 : congés payés en jours ouvrables et ouvrés

## Un seul vocabulaire
`PaidLeaveRules` est le seul lecteur. Bases : **ouvrables** (lundi → samedi, hors jours fériés chômés) et **ouvrés** (jours
de travail de l'entreprise). Équivalence sans perte de droits : ouvrés = ouvrables × jours travaillés par semaine / 6
(30 ouvrables = 25 ouvrés sur 5 jours, 20 sur 4 jours). Les anciens libellés sont normalisés ici seulement (Marché
« 25 working_days » = 25 ouvrés ; extraction conventionnelle « jours ouvrables » = ouvrables) ; une unité inconnue n'est jamais devinée.

Source : disposition conventionnelle **validée** pour la population du contrat (seulement si au moins égale à la loi) →
dernière version **validée** du Marché à la date (une version plus récente en revue ne la remplace jamais).
Référentiel officiel (ADR-925) : L3141-3 (30 ouvrables), R3141-4 (période de référence au 1er juin), L3141-5 / L3141-5-1 /
L3141-6 (absences assimilées, maladie non professionnelle à 2 ouvrables par mois dans la limite de 24, réduction proportionnelle des autres absences).

## Règles opérationnelles
| Étape | Comportement |
|---|---|
| Base du type | `metadata.paid_leave {basis, entitlement: inherited|own}` ; sans réglage = type **historique**, inchangé |
| Adoption | aperçu (règle, droit annuel dans la base, soldes convertis) → adoption explicite ; conversion de base = **une écriture d'ajustement tracée par personne**, historique jamais réécrit ; refus si conversion non confirmée, si un droit propre est inférieur à la règle, ou si « suivre la règle » abaisserait un droit actuel plus favorable |
| Acquisition | droit hérité = la règle à la fin du mois (une règle validée s'applique d'elle-même à sa date) ; droit propre jamais inférieur ; temps partiel = mêmes droits ; maladie = taux réduit plafonné sur la période ; absences non assimilées = prorata ; arrondi au centième supérieur ; base de calcul conservée sur l'écriture |
| Décompte | du premier jour où la personne aurait travaillé jusqu'à la veille de la reprise ; ouvrables : lundi → samedi ; ouvrés : jours de l'entreprise ; jours fériés non travaillés exclus ; temps partiel compté comme un temps plein |
| Demande | pour un type configuré, le **serveur** compte (le chiffre du formulaire est conservé, jamais débité s'il diffère) |
| Validation / débit / solde | inchangés (même grand livre) |
| Export | colonne « Base des jours » (ouvrables / ouvrés ; vide = décompte propre du type) |
| Configuration | « appliqué » quand le type de la société suit la règle ; sinon « à décider » (choisir la base) |

## Vigilance ADR-925 (convention 16)
L'article 12 de l'IDCC 16 (1982) fixe « la durée légale à 39 heures » : ses tranches 40ᵉ–47ᵉ renvoient à l'ancienne
durée légale. Les heures entre 35 h et 39 h sont des heures d'équivalence pour le **personnel roulant** et des heures
supplémentaires pour le **personnel sédentaire** : le régime dépend de l'**emploi**, pas des catégories ouvrier / employé /
TAM / cadre, et Leezr ne porte pas cette distinction. Ces heures restent **à décider** (cause `below_agreement_scale`),
avec les majorations de nuit inconnues, en **décision prioritaire** de paie (`PayrollDecisions`) ; rien n'est rémunéré d'office.
La validation de recette de cette disposition sur le clone (ADR-925) était trop littérale : à revoir par le juriste avec la population « personnel roulant ».

## Non résolu
- Distinction personnel roulant / sédentaire (population conventionnelle) ; durées d'équivalence (décret).
- Jours supplémentaires conventionnels (ancienneté, fractionnement L3141-19/23) : aucune disposition extraite ni validée.
- Catégorie « maladie » : un arrêt AT/MP doit utiliser la catégorie `work_accident` (sinon il serait réduit à tort).
- Caisses de congés (période au 1er avril) : exception signalée, non appliquée.
- Sociétés existantes : aucune adoption automatique — décision de chaque société (aperçu + conversion confirmée).

## Résultats
- Tests : `Adr926PaidLeaveTest` (6), mises à jour `Adr925FrenchLegalReferentialTest`, `Adr844WorkforceTimeExportTest`, `Adr922OperationalComplianceTest`.
- Clone : lecture officielle (1 nouvelle version, 2 créées), validation de recette, scénarios `clone-scenarios.txt`.
- leezr : inchangé (aucun réglage de congés, aucune version officielle).

## ADR-926.1 — sécurisation avant le lot 4
- **Jours d'ouverture ≠ jours individuels** : l'équivalence ouvrables ↔ ouvrés et le décompte en ouvrés utilisent uniquement
  l'organisation de l'**entreprise** (jamais les jours d'un temps partiel) ; 5 semaines = 30 ouvrables = 25 ouvrés (5 jours d'ouverture), 30 ouvrés si l'entreprise ouvre 6 jours.
- **Précision sans dérive** : chaque mois crédite l'arrondi du **cumul exact** de la période moins le déjà crédité (25 ouvrés sur 12 mois = 25,00 ; l'arrondi mensuel supérieur aurait donné 25,08 puis 26 à l'arrondi légal).
- **Arrondi légal (L3141-7)** à la clôture de la période d'acquisition : `PaidLeaveAcquisitionClosing` / `leave:round-acquisition {company} {start} [--apply]`, une écriture d'ajustement par personne et par type, rejouable, appliquée seulement si la règle d'arrondi et la période de référence sont validées et la période terminée ; types historiques jamais concernés.
- Tests : `Adr9261LeaveHardeningTest` (3).
