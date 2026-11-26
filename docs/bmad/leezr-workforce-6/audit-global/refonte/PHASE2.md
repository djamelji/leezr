# ADR-910 — Phase 2 : R1.1, R4, R5, R6, R7 (2026-11-26, local)

**Garde-fous respectés** :
- aucune migration, aucun push, aucun déploiement ;
- aucun planificateur global, aucune installation système ;
- aucune écriture métier sur leezr ;
- recettes sur clones marqués uniquement.

Statut détaillé par anomalie : `STATUTS.md`.

## A — Pré-paie sécurisée (R1.1)

**Avant** (recette R0 sur `leezr_audit_r910`) : une période de 54 personnes a été validée puis exportée avec 9 lignes et 45 exclusions « aucune activité rémunérée », justifiées par une note.

**Relecture de cette même période avec les règles R1.1** (en lecture seule ; une période exportée n'est jamais modifiée) :
- 0 exclusion valable, 45 manquants ;
- 8 lignes bloquées sur des heures non valorisées (Karim : 25 h).

**Recette sur un clone neuf de leezr** (`leezr_audit_r911`, qui contient les opérations manuelles du 26/11 ; trace `r11/traces/`) :
- **Les contournements sont refusés, à l'écran comme par l'API** :
  - la boîte d'exclusion ne propose plus que deux motifs vérifiables ;
  - « aucune activité », « parti avant » et « autre » sont refusés (422) ;
  - une suspension non couverte par des absences non payées approuvées est refusée (« 31 jour(s) non couverts ») ;
  - un « autre circuit » est refusé sans référence ;
  - Camille est refusée parce que Leezr enregistre son temps (contradiction) ;
  - un auteur ne peut pas approuver sa propre exclusion.
- **Exclusion légitime de Nadia** : elle est proposée avec une référence, reste « en attente » (la validation est refusée), puis la gestionnaire de paie l'approuve. Le motif, la référence, l'auteur, l'approbateur et l'historique sont enregistrés.
- **Heures non valorisées** :
  - Karim : la quantité et les variables manquantes (qualification, taux validé) sont affichées ; la gestionnaire de paie décide de les transmettre comme quantité à valoriser. Le montant reste marqué « incomplet ».
  - Sur la société 1, **174 h 44** ne sont pas valorisées (8 personnes) : c'est la réalité des données, aucun taux n'est inventé.
- **La société 1 reste incomplète, et c'est légitime** :
  - **36 personnes** sont attendues sans rémunération au contrat (données incomplètes) : il faut compléter la donnée, ce n'est pas une exclusion ;
  - 2 sont sans feuille de temps.
  - La validation reste donc refusée.
  - Un **export partiel** (9 / 54) est fait depuis l'écran : il est étiqueté « partiel », et la période reste ouverte.
- **Parcours complet légitime** sur « Atelier Paie R11 » (feuilles hebdomadaires, dont une à cheval sur deux mois) :
  - Gamma est exclue sur preuve (absence non payée n° 88) ;
  - les 22 h de Beta sont reportées ;
  - la période est validée sans note ;
  - l'export sans confirmation est refusé, puis la boîte « Conséquences de l'export » s'affiche (2 lignes sur 3, Gamma exclue avec son motif, 22 h non valorisées) ;
  - la période est exportée ;
  - en novembre, les 22 h de Beta reviennent, « toujours dues, à qualifier ».

## B — R4 : nuit, conformité, jours fériés
- **GA-39** — une règle unique fixe le jour de référence d'un pointage (`PunchDay`). La reprise de 02:00 de Marc appartient à son poste de nuit du 21/10 :
  - la journée du 21 montre ses 2 pointages, celle du 22 aucun ;
  - aucun « travail non planifié » le 22, ni dans la présence ni dans la feuille ;
  - un vrai pointage hors planning reste signalé.
- **Jours fériés** :
  - le créneau du 11 novembre est signalé « jour férié (Armistice 1918) », sans effet juridique ; le planning reste « non vérifiable » ;
  - une année sans calendrier est dite ;
  - la feuille de temps utilise le même calendrier territorial.
- **GA-15** — la feuille de temps n'affiche plus « Conforme » sur une valeur légale non validée : elle est « non vérifiable », avec le statut de la règle. Les 37 règles FR restent « à revoir » : **D-1**.
- **Repos entre créneaux** : le repos quotidien se contrôle entre deux journées travaillées (les coupures d'une même journée ne sont pas concernées), en instants. Pas de changement.

## C — R5 : congés
- **GA-17** : samedi → lundi = 1 jour (lundi). La base de calcul est renvoyée au formulaire :
  - samedi et dimanche, repos ;
  - la semaine du planning publié, sinon la semaine du contrat ;
  - un temps partiel planifié lundi, mercredi et samedi compte 3 jours ;
  - les jours fériés non travaillés sont exclus.
  - Le mode légal ouvrés / ouvrables reste **D-2**.
- **GA-18** :
  - un mois futur ou en cours est refusé ;
  - les mois s'acquièrent dans l'ordre ;
  - le lot mensuel crédite le mois écoulé ;
  - le mois en cours est une projection affichée « en cours d'acquisition », jamais utilisable.
- **Inchangé** : reports, expirations et clôture (C5) ; aucune clôture ni expiration réelle sur leezr.

## D — R6 : statut du travailleur
- `Employee::workerStatus()` lit le statut déclaré avec le type de contrat. Les paires incohérentes deviennent « à confirmer » :
  - freelance avec un statut vide ou salarié ;
  - CDI, CDD, stage ou alternance avec un statut indépendant.
- **Tant que le statut n'est pas confirmé** :
  - la personne bloque la paie salariale (elle n'est jamais exclue) ;
  - aucun congé payé n'est acquis ni demandable ;
  - aucun export, ni en variables de salaire ni en prestations.
- **Confirmation** : elle exige un motif, est liée au contrat et tracée.
- **Statut visible** dans l'identité de la fiche.
- **Indépendant cohérent** : hors paie salariale, sans congés payés, ses prestations approuvées sont exportées « à régler ».
- **Aucune réécriture automatique** de l'historique.
- **Défaut trouvé pendant la recette et corrigé** : une ligne de salaire calculée avant un changement de statut restait « calculée ». Le statut courant est désormais recontrôlé sur chaque ligne.

## E — R7 : UI/UX
- **Messages** : 192 refus Workforce sur 164 clés traduites (fr / en), plus 7 messages des lignes de paie. Un test d'invariant interdit tout nouveau refus en anglais codé en dur.
- **Libellés** : plus aucun code brut sur les écrans parcourus.
- **Menu** : libellés longs sur deux lignes.
- **Dates** : dans la langue de l'interface.
- **Accessibilité** :
  - lien d'évitement en premier arrêt clavier, vérifié sur desktop, mobile, clair et sombre ;
  - noms accessibles pour les sélecteurs de date, les barres de couverture, les couleurs et les icônes du menu ;
  - menu masqué `inert` sur mobile ;
  - axe : il ne reste que 2 infobulles vides de `@layouts` par page.
- **Moins de manipulations** : une feuille soumise devenue obsolète se régénère en une action (avant : rejeter → rouvrir → régénérer → soumettre).
- **Passe visuelle** (`r7/captures/`, 24 captures) : aucun défilement horizontal, aucun bouton sans nom.

## F — leezr.test : état réel (lecture seule, rien de modifié)
| Opération manuelle (acteur 1, Chrome réel) | État actuel | Conséquence |
|---|---|---|
| Bascule du décompte **C4** de la société 1 (politique n° 20, à partir du 26/11/2026) | active | Novembre reste en décompte hérité (la période commence le 01/11). Dès **décembre**, les heures supplémentaires et complémentaires viennent de C4. Comme aucune règle FR n'est validée, ces tranches n'ont **pas de taux** : avec R1.1, elles bloqueront chaque ligne concernée jusqu'à une décision, et ne seront jamais valorisées. Rien n'est présenté comme conforme |
| 52 feuilles de novembre générées | 52 brouillons | à approuver puis verrouiller ; elles couvrent un mois en cours |
| 2 feuilles verrouillées (137, 141 : semaine 26/10 → 01/11) | verrouillées | utilisables en paie d'octobre et de novembre (semaine à cheval) |
| Recalcul de la période de paie 13 (novembre, 17:33) | « calculée », 0 salarié | obsolète : calculée avant la génération des feuilles ; à recalculer ; la validation est refusée en l'état |
| Créneau 6639 (26/11, 08:45 → 17:30, salariée 1340) | publié | aucune |
| Pointage 1244 (04/11, 09:00 → 14:00 UTC) | modifié à 17:50 | entre dans la feuille de novembre |
| **Nouveau** : établissement n° 1 créé à 19:59 | créé | sa subdivision fixe désormais le calendrier des jours fériés et les règles territoriales des personnes qui y sont rattachées |
| Historique des congés (antérieur) | acquisitions de novembre posées le 12/11 (salarié 1732), et d'octobre le 31/10 | ces projections antérieures à R5 ne sont **pas réécrites** ; le lot de décembre ne les double pas (clé idempotente) |

Les nouvelles recettes partent d'un clone **neuf de l'état actuel** (`leezr_audit_r911`), avec ces opérations, et non plus d'un dump antérieur. Elles sont compatibles : le C4 de décembre n'affecte pas octobre, et les feuilles de novembre ne gênent pas la recette d'octobre.

## G — Synchronisation limitée : **non exécutée sur leezr**
Étapes réalisées :
1. **Cible confirmée** : MySQL local, base `leezr`, environnement `local`.
2. **Sauvegarde restaurable** :
   - fichier `leezr-presync-<horodatage>.sql`, 5,2 Mo, empreinte SHA-256 `386d167f…` ;
   - restaurée dans le clone marqué `leezr_audit_bkcheck` : contrôle par empreinte des 246 tables, identiques.
3. **Simulation sur leezr** (`system:sync --dry-run`) : empreinte de leezr identique avant et après.
4. **Écritures prévues** :
   - 7 créations autorisées : la permission `workforce.planning_publish_team` et les 6 sujets d'absence ;
   - **2 mises à jour de permissions existantes**, sur le libellé seulement : `planning_publish` devient « Publish Planning (Company) », `time_approve` devient « Lock Timesheets for Payroll » ;
   - 5 conflits connus, préservés.
5. **Exécution réelle sur le clone restauré** : seules changent les tables `company_permissions`, `notification_topics` et `system_sync_baselines` (la comptabilité propre de la synchronisation). Aucun rôle, aucune affectation de permission, aucun mot de passe, aucune appartenance, aucun paramètre administré. La permission d'équipe n'est attribuée à aucun rôle.
6. **Décision** : les 2 mises à jour de libellé sont des modifications de permissions existantes, que le GO exclut. **`system:sync` n'est donc pas exécuté sur leezr.**

**Options à décider** :
- (a) un GO incluant ces 2 libellés : cosmétique, l'écran affiche déjà les libellés traduits ;
- (b) reporter la synchronisation.

## H — Prérequis d'exploitation (rien n'a été installé ni activé)
- **Antivirus ClamAV** :
  - situation : sans ClamAV, tout justificatif est refusé ; l'écran le dit déjà (GA-11) ;
  - à installer : `clamd` ;
  - à configurer : le socket de l'application ;
  - à prévoir : une quarantaine (fichiers refusés conservés hors coffre) et un contrôle de santé dans le cockpit Automatisations.
- **Planificateur Workforce** : il ne tourne pas localement, et l'écran le signale. Sont concernés :
  - la détection de présence ;
  - les échéances de justificatifs (`workforce:sweep-absence-justifications`, toutes les heures) ;
  - l'acquisition (`leave:accrue`, le 1er du mois, pour le mois écoulé) ;
  - la consommation (`leave:consume-due`).
  - Leur mise en service exige une autorisation distincte et un planificateur limité (jamais le planificateur global sur leezr.test).
- **Règles FR (D-1)** : 37 règles « à revoir », aucune validée. Elles portent notamment sur :
  - les repos et durées maximales ;
  - les taux de majoration (C4) ;
  - la suspension d'acquisition des congés ;
  - la semaine de référence et les jours fériés chômés.
  - Sans relecture juridique : planning « non vérifiable », heures au-delà du seuil non valorisées, aucune conformité affichée.
- **Exports spécialisés et DSN** : non opérationnels en réel (passerelle de test, pas de dépôt net-entreprises). L'export de paie est un fichier de préparation, pas une paie réglementaire.
- **Sécurité ADR-900/901** : chantier séparé, toujours bloquant pour toute mise en service.

## Résultats des contrôles
**Tests et build** :
- **PHPUnit** : 5 221 réussis, 0 échec, 13 ignorés.
- **Tests JS** : 75 réussis, 0 échec.
- **Build** : OK.

**E2E sur 4 clones neufs de l'état actuel de leezr** (avec les opérations manuelles) : 197 réussis, 0 échec, 1 ignoré (exploration d'audit).
- **Compatibilité testée et non contournée.**
  - Un premier passage sur l'état actuel a donné 3 échecs, alors que les mêmes specs passaient sur le dump de 17:32. Ils venaient des données réelles, pas d'une régression :
    - **EB3** : la première feuille en brouillon est désormais une feuille de novembre avec une « absence présumée », que le produit refuse, à raison, de qualifier « justifié ». Le spec choisit maintenant la qualification autorisée pour chaque type d'incident.
    - **P1A et EB4** : avec 52 brouillons de plus, la feuille du test n'était plus sur la première page de la liste. C'était un vrai défaut d'ergonomie : une liste de feuilles sans recherche par personne. Corrigé (R7) : champ « Rechercher une personne » dans la liste des feuilles (nom, prénom, matricule ; API `search`), et les specs l'utilisent.

**Recette finale** sur un clone neuf de l'état actuel (`leezr_audit_r912` ; traces `final/traces/`) :
- **Rejeu R0** : refus.
- **Circuit normal** : terminé.
- **R1.1** : A1 à A7 et B1 à B7 conformes.
- **R4 à R6** : conformes.
- **Seule « erreur » de trace** : l'ancienne étape R0-8 de la recette R0, qui cherche le choix « Aucune activité ». Ce choix n'existe plus : c'est la preuve attendue.

**Nettoyage** : serveurs de recette arrêtés et clones temporaires supprimés. Restent les clones de preuve `leezr_audit_r910` (R0, avant) et `leezr_audit_r912` (final).

## Décisions demandées
- **D-1** : relecture juridique des règles FR (conformité, majorations, jours fériés chômés).
- **D-2** : décompte des congés en jours ouvrés ou ouvrables.
- **D-7** : statut juridique d'un contrat freelance (indépendant ou prestataire).
- **D-8** : ClamAV et planificateur en exploitation.
- **D-9 (nouveau)** : dans une société à un seul validateur de paie, une exclusion « autre circuit » ne peut pas recevoir d'approbation indépendante. Faut-il un tiers (expert-comptable), ou un export partiel ?
- **D-10 (nouveau)** : jour de référence d'une nuit à cheval sur la semaine (dimanche → lundi) pour le décompte hebdomadaire. Aujourd'hui, les minutes vont au jour civil (ADR-893) et le pointage au poste.
- **Synchronisation** : options (a) ou (b) de l'étape G.

## Verdict commercial
**Workforce n'est pas prêt à être commercialisé** :
- aucune règle FR n'est validée juridiquement (D-1) ;
- les heures au-delà du seuil ne sont pas valorisables ;
- l'antivirus et le planificateur ne sont pas en service ;
- la DSN n'est pas réelle ;
- la sécurité ADR-900/901 est toujours ouverte.

Les P0 de pré-paie (GA-01, GA-02) et les contournements d'exclusion ne sont plus reproductibles.
