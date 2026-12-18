# Paie de novembre 2026 · audit ciblé du 18 décembre

**Verdict de recette du run 4 — incomplet.** Les calculs financiers existent pour 11 personnes. Aucune ligne n’est prête à valider. La génération des bulletins de simulation reste fermée.

Périmètre étudié sur DEV en lecture seule, Leezr Logistics, du 1er au 30 novembre 2026, version `68aee24e6`. Les corrections décrites ci-dessous sont locales. Aucun changement de taux, de mode de décompte, d’exclusion ou d’approbation lors de cet audit.

## 1. Trois calendriers à distinguer

| Élément | Source et constat | Conséquence |
|---|---|---|
| Paie | Les périodes existantes couvrent septembre, octobre et novembre, chaque fois du premier au dernier jour du mois. Pour novembre et décembre, 19 contrats actifs en fin de mois et 15 rémunérations actives rattachées, toutes mensuelles. Le périmètre attendu se calcule séparément, sur toute la période. | La fréquence des rémunérations connues donne une proposition de dates. Elle ne démontre ni une règle unique de société ni la complétude des rémunérations. |
| Feuille de temps | La feuille 35, verrouillée, couvre tout novembre. L’embauche de SIM11-12 le 16 ramène la fenêtre d’emploi au 16–30. | L’ancienne comparaison dans `PayrollTimeSource::aggregate` classait à tort cette réduction comme un chevauchement. Correction locale testée pour une entrée et une sortie. Les minutes restent limitées à l’emploi. Un véritable débordement de feuille reste signalé à titre informatif. |
| Semaine de référence | Le premier jour de semaine de l’organisation est le lundi, hérité du marché. Le 1er novembre est un dimanche et le 30 un lundi. Les semaines du 26 octobre au 1er novembre et du 30 novembre au 6 décembre traversent réellement une frontière mensuelle. | Le choix d’affichage ne suffit pas à établir la règle de décompte. Le moteur C4 signale les semaines incomplètes. Les déplacer, les proratiser ou les rattacher arbitrairement à un mois modifierait le calcul. |

Sur DEV, le formulaire proposait le mois suivant le premier résultat de la liste. Seul le doublon exact avec clé d’idempotence était refusé. Aucun traitement planifié de création des cycles ni paramètre de société définissant ce traitement n’a été retrouvé dans le circuit de paie.

**Correction locale.** `PayrollCalendar` calcule les intervalles manquants depuis la première période de la fenêtre examinée (mois courant et douze mois précédents), jusqu’au prochain cycle inclus. Il utilise les fréquences datées disponibles, le fuseau du marché et, si nécessaire, le premier jour de semaine de la société. La quinzaine exige un point de départ de quatorze jours. Les fréquences absentes, mixtes et les périodes atypiques sont signalées. Un clic prépare les dates, le préparateur confirme la création du brouillon. Les créations concurrentes sont sérialisées par société et tout recouvrement, même d’un jour, est refusé. Les périodes existantes sont préservées.

**Décision produit encore nécessaire pour une création sans intervention.** Définir la fréquence de référence en cas de régimes différents, la première échéance, les éventuels décalages de clôture, le traitement des trous historiques et l’activation explicite par société. Aucune écriture à l’ouverture d’une page. Le calendrier ne soumet, n’approuve, ne verrouille et ne valide rien.

## 2. Pourquoi les documents sont absents

| Population | État sur DEV | Résolution et contrôle |
|---|---|---|
| 10 exclusions valides | Les dix noms réapparaissaient dans les anciennes anomalies de préparation. | Garder les preuves et l’historique. Les retirer des corrections en attente. Écarter les exclusions des traitements groupés de feuilles. |
| 11 lignes avec calcul brut-net | 5 250 minutes de quantités sans valorisation. Certaines majorations portent sur des heures également mesurées ailleurs. Une ancienne décision porte sur 651 minutes, la nouvelle quantité est de 27 minutes. | Le valideur prend une décision explicite par personne et la justifie. Le serveur contrôle la quantité affichée sous verrou. Les montants restent incomplets après une décision. Les 87 h 30 ne constituent pas nécessairement une durée de travail distincte. |
| SIM11-04 | Contrat de 24 h par semaine. Sur 107 h 42 travaillées, dépassements de 90, 100 et 48 minutes sur trois semaines, soit 3 h 58. L’ancien seuil quotidien mesure par ailleurs 16 h 42. | Ne pas additionner ces deux mesures. ADR-826 refuse la préparation historique. La comparaison C4 renvoie notamment `reference_week_to_review`, `weekly_hours_legal_to_review` et `week_cut_by_period`. Le référent paie doit qualifier le traitement applicable à cette période. Une activation rétroactive est interdite par `CountingSwitch`. |
| Une personne hors de la série SIM11 | Feuille en brouillon sans pointage. L’exclusion antérieure a été approuvée puis retirée. | Contrôler la feuille et sa source. Si elle relève de cette paie, suivre soumission, approbation et verrouillage. Toute nouvelle exclusion déclarée exige une preuve et un autre valideur. Aucun rétablissement automatique. |

Le signalement erroné de la feuille 35 était informatif. Sa disparition après recalcul ne débloquera pas les 13 personnes. Le passage de 23 attendus à 11 lignes préparées et 0 prête est cohérent une fois les états distingués.

## 3. Actions, droits et récupération

| Risque vérifié | Traitement local | Limite |
|---|---|---|
| Perte de l’ancien état si le recalcul échoue entre effacement et reconstruction | Transaction couvrant le retour au brouillon et la reconstruction, état relu sous verrou. Test d’interruption et de double calcul. | Le calcul brut-net suivant reste une étape distincte. Les scripts qui modifient directement les données ne font pas partie de cette garantie. |
| Une période incomplète était présentée comme prête à valider | Liste et détail distinguent lignes préparées, personnes prêtes, exclusions et blocages. Les anomalies de préparation résolues restent dans l’historique. | Les contrôles finaux restent ceux de `ValidatePayrollUseCase`. |
| Action indifférenciée sur les feuilles | Présenter la feuille pertinente, le temps travaillé et les anomalies. Soumettre, approuver ou verrouiller après confirmation via les routes métier existantes. Les actions groupées tiennent compte du périmètre temps et des exclusions. | Un préparateur sans droit sur le temps ne reçoit pas le lien ou les détails réservés. |
| Absence de solution dans le rôle courant | Demande de correction nominative à copier, avec dates et motifs. Détail hebdomadaire pour le rôle habilité. Le proposant ne peut pas approuver sa propre exclusion. | La copie n’envoie rien. Il reste à qualifier le suivi d’une délégation jusqu’à sa résolution. |
| Bouton inactif sans explication | Décision suivante sur les heures, motif de l’indisponibilité des brouillons et téléchargement authentifié pour les documents accessibles. | La génération reste réservée à la période et aux calculs validés, sans anomalie bloquante, avec les droits documentaires. |

**Actionable by Design — partiellement satisfait.** Les anomalies techniques d’une feuille et les décisions de quantité ont une action dans le parcours. Le traitement historique du temps partiel reste bloquant. La demande destinée à un autre rôle n’est pas un circuit d’affectation et de retour. Les autres profils et anomalies hors de ce scénario restent à réceptionner.

## 4. Reprise après livraison autorisée

1. Comparer à nouveau le SHA de DEV, le run, les 23 personnes, les décisions et les états des feuilles. Interrompre la reprise si les données ont changé.
2. Résoudre les deux dossiers sans ligne. Ne pas utiliser la génération groupée pour remplacer une feuille déjà existante. Ne pas emprunter le compte du second valideur.
3. Recalculer par les cas d’usage, contrôler les lignes et les montants, puis instruire les quantités actualisées. Vérifier que l’alerte de la feuille 35 est absente et qu’aucune minute hors emploi n’est ajoutée.
4. Après contrôle de complétude et validation autorisée, générer uniquement les brouillons de simulation. Contrôler la mention de simulation et le détail des éléments non valorisés. Aucun officiel, fichier de déclaration ou export définitif dans cette reprise.

## 5. Vérification du correctif local

Base `fix/pay-fix-b1` sur `68aee24e6`, avec les modifications du répertoire de travail. La CI verte de cette base ne couvre pas ce nouveau lot.

| Vérification | Résultat |
|---|---|
| SQLite en mémoire, filtre paie, bulletins, semaines, feuilles et architecture | 456 réussis, 14 897 assertions. Les contrôles INV-PERM-002 et INV-FE-002 sont désactivés dans la suite. |
| MySQL temporaire, cinq classes ciblées | 53 réussis, 267 assertions. PHPUnit signale 13 dépréciations. |
| Vérification Leezr du front | 138 tests JavaScript réussis, ESLint de la CI et compilation réussis. |
| Playwright sur `leezr_recipe_payfix68aee24e6e` | `workforce-payroll-workflow.spec.js` réussi en 26,3 s. Création d’une période, calcul, refus de validation et de génération prématurée, proposition d’exclusion et refus de l’auto-approbation, ouverture et fermeture de la demande de correction, export partiel local laissant la période ouverte. |

Le premier passage navigateur attendait un téléchargement alors que le dialogue de demande était encore ouvert. Le scénario final utilise le bouton de fermeture et vérifie la disparition du dialogue avant de poursuivre. Aucune modification de la règle d’export.

### Sorties du vérificateur Leezr

Le contrôle PHP ciblé et les tests MySQL sont exécutés séparément. La recette navigateur utilise le clone marqué et le même build que la vérification du front.

```text
Leezr verify — results
CHECK              | RESULT
-------------------+-------------------------------------------------------------
invariants         | RAN-PASS (10s, log /var/folders/rp/r8hmx6j974jcmz74hdnqk7h00000gn/T/leezr-verify.AvA0AU/invariants.log)
phpunit-targeted   | SKIPPED (not in --only)
js-tests           | RAN-PASS (3s, log /var/folders/rp/r8hmx6j974jcmz74hdnqk7h00000gn/T/leezr-verify.AvA0AU/js-tests.log)
eslint             | RAN-PASS (0s, log /var/folders/rp/r8hmx6j974jcmz74hdnqk7h00000gn/T/leezr-verify.AvA0AU/eslint.log)
build              | RAN-PASS (18s, log /var/folders/rp/r8hmx6j974jcmz74hdnqk7h00000gn/T/leezr-verify.AvA0AU/build.log)
migrations-review  | SKIPPED (not in --only)
e2e                | SKIPPED (not in --only)

Leezr verify — results
CHECK              | RESULT
-------------------+-------------------------------------------------------------
invariants         | SKIPPED (not in --only)
phpunit-targeted   | SKIPPED (not in --only)
js-tests           | SKIPPED (not in --only)
eslint             | SKIPPED (not in --only)
build              | SKIPPED (not in --only)
migrations-review  | SKIPPED (not in --only)
e2e                | RAN-PASS (27s, log /var/folders/rp/r8hmx6j974jcmz74hdnqk7h00000gn/T/leezr-verify.cMflQJ/e2e.log)
```

**Publication en attente.** Aucun changement de schéma. Aucune publication depuis cet audit. La suite complète, la CI du nouveau lot et le GO DEV restent à obtenir avant promotion par le circuit habituel.
