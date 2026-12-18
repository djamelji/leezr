# Novembre 2026 · cohérence de la prépaie

## Besoin et situation au 17 décembre (DEV, e1b4eee11)

Le run 4 doit conduire aux corrections réelles avant tout brouillon. Lecture seule, société et mois vérifiés. Création à 17:02 UTC. Une exclusion retirée à 19:49:00, recalcul à 19:49:34, dernier événement de calcul à 19:51:07. Les dernières approbations des feuilles actuelles se terminent à 21:11:30. Aucun verrouillage de ces douze feuilles observé. Les événements ne permettent pas d'attribuer la disparition des lignes.

23 attendus, 10 exclusions maintenues, 13 manquants dont 12 feuilles SIM11 approuvées et un brouillon hors simulation. En-tête computed avec 11 personnes et un brut, zéro ligne et zéro calcul en base, aucun bulletin lié. Les anomalies enregistrées (dont temps partiel) sont historiques. Les 22 feuilles ont changé depuis le calcul. L'ancien manifeste ne prouve pas l'état présent.

## Domaine et décisions de mise en œuvre

- ADR-910, ADR-912, ADR-925. Distinguer population attendue, lignes préparées et calculs financiers. Un montant indisponible ne vaut pas zéro. La lecture ne répare pas la base et ne modifie aucun statut.
- Contrôler les lignes et les sources avant utilisation des montants. Refuser un calcul financier sans ligne, ne pas valider ni exporter partiellement un instantané périmé. Conserver recalcul, validations métier, droits, historiques et périodes closes.
- Réutiliser PayrollTimeSource et le périmètre Temps. Pour chaque feuille ouverte d'une personne manquante, guider vers le geste permis sur cette feuille ou indiquer à qui demander ce geste. Une consultation générale ou une exclusion ne résout pas une anomalie. Ne jamais se substituer à l'approbateur.
- UI existante du run, VAlert, VBtn et VListItem (inventaire Vuexy), FR/EN. Aucun nouveau composant graphique.

## Reprise sous autorisation

Recontrôler société, mois, exclusions, identifiants et statuts. Verrouiller uniquement les feuilles de simulation approuvées via le service métier. Recalculer la période et relire les motifs, notamment le décompte temps partiel. Faire instruire la feuille hors simulation par le responsable habilité. Ne retirer ni ajouter d'exclusion, ne pas activer C4 ni choisir de taux pour débloquer. Une fois les calculs complets, la validation autorisée et les contrôles passés, appeler uniquement GeneratePayslipDraftsUseCase. Vérifier la mention de simulation et les éléments non valorisés. Ne pas exécuter la phase 7 générique qui enchaîne validation, officiels et export.

## Résultat de la reprise DEV

Après accord, transaction sur le run 4 avec contrôle du manifeste, de l'acteur et des droits, verrouillage des 12 feuilles par LockTimesheetUseCase et recalcul par RecomputePayrollUseCase puis ComputePayrollCalculationsUseCase. Aucune autre feuille modifiée. Effectif et brut réconciliés avec les lignes, aucune source périmée. Moteur historique maintenu.

| Situation | Suite métier |
| --- | --- |
| 11 lignes préparées, 11 calculs sans erreur du moteur, 0 ligne prête | Les 11 ont des heures non qualifiées, dont 2 avec des majorations sans taux établi. Le valideur traite chaque quantité avec justification, transmission pour valorisation ou report. Le montant demeure incomplet. |
| 1 salarié à temps partiel hors capacité du moteur historique | Simuler le décompte daté. Aucune activation ni qualification de règle implicite. |
| 1 autre salarié hors simulation | Soumettre, faire approuver et verrouiller son brouillon par les acteurs habilités après contrôle des données. |
| 10 exclusions | Inchangées. La décision de paie n'est pas une exclusion de convenance. |

Population incomplète, aucune validation, aucun document généré, aucun export. Le contrôle des permissions sur les feuilles appartient au serveur. La qualification Actionable by Design reste partielle jusqu'à recette des profils, des autorisations et des parcours de relais.
