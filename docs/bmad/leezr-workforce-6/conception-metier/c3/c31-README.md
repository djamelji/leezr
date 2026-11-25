# Lot C3.1 — Les quatre incohérences des diagnostics C3 (ADR-907)

GO du 2026-11-25, C3.1 uniquement (C2 / C4 non commencés). Local et clones ; aucune écriture métier sur `leezr`.

## 1. Remplacements rattachés au créneau et au besoin du titulaire
- **Avant** : le contrôle de sureffectif ignorait le créneau du titulaire (avant ET après) → un besoin déjà couvert par
  une autre personne faisait apparaître le remplaçant comme un ajout.
- **Après** : la référence est la couverture **prévue avec le titulaire** (son créneau compté présent même s'il est
  absent, `CoverageReadModel` `$plannedPresenceShiftIds`) ; avec le remplacement, le créneau du titulaire est remplacé
  par celui du remplaçant (`replaces_shift_id`, même modèle / lieu → même besoin). Un remplacement n'est donc jamais un
  sureffectif **nouveau** ; le titulaire reste absent et son créneau conservé (historique).
- **Vraies alertes conservées** : toute personne **ajoutée** au plan au-delà du besoin demande toujours la confirmation
  (`overstaffing_requires_confirmation`, test) ; un dépassement déjà planifié reste affiché dans la couverture.
- Test P1 « remplacement au-delà du besoin » adapté à la règle (le titulaire y était présent, la journée déjà à 3 pour
  2 : le remplacement n'ajoute personne) — l'excès reste vérifié visible dans la couverture.

## 2. Qualification par le manager dans son périmètre
- Nouvelle permission **`workforce.presence_qualify`** (+ profil dédié « Qualification du temps manquant », aucun
  profil existant modifié), **jamais attribuée automatiquement** ; `time_manage` n'est jamais donné.
- Règle serveur unique `WorkforceAccess::canQualifyPresence()` (route, panneau d'incident, panneau « Journée ») :
  `time_manage` → société ; `presence_qualify` → périmètre temps du demandeur (société s'il a un droit temps société,
  sinon ses rapports directs) ; `timesheet_approve_team` → rapports directs ; **jamais soi-même**.

## 3. Régularisations dans la pré-paie
- Statut de traitement (migration additive) : **à traiter → intégrée** dans UNE période de paie **ultérieure** encore
  ouverte (brouillon / calculée) comme **ajustement distinct**, ou **écartée** avec motif ; remise à traiter possible
  tant que la période est ouverte. Jamais la période de la journée corrigée, jamais deux périodes (pas de double
  comptage), feuille verrouillée et totaux calculés intacts, **aucun montant calculé** (C4 / C6). Tout est journalisé.
- Écrans : pré-paie › onglet **Régularisations** (filtres par statut, auteur, feuille verrouillée concernée,
  période d'intégration, qui / quand / note) ; détail d'une période › **ajustements de régularisation** ; panneau
  « Journée » : statut de traitement.

## 4. Fuseaux
- `ShiftRuleValidator` : le créneau candidat est lu dans **son** fuseau (passé par création / modification /
  publication ; sinon celui du salarié : lieu → établissement → Market), les voisins dans le leur.
- Détection : jours évalués jusqu'au **jour local le plus avancé** parmi les fuseaux de la société (Market, lieux,
  établissements) ; la veille se règle depuis le fuseau le **plus en retard** ; chaque ligne de l'évaluateur porte le
  fuseau de la personne. Test : lieu à La Réunion (UTC+4) et Paris, autour de minuit.

## 5. Détection : planificateur, workers, santé
- Besoin réel : le **planificateur** (`schedule:run` chaque minute → détecteur toutes les 5 min). **Aucun worker de
  file** n'est nécessaire à la détection (notifications internes en base / temps réel, sans e-mail en file).
- `PresenceDetectionHealth` — trois niveaux distincts : **installé** (tables, commande, déclaration au registre) ·
  **exécuté** (battement du planificateur + dernière exécution réelle du détecteur ≤ 15 min) · **actif** par société
  (activée, à jour). Exposé : commande `workforce:presence-health`, section « Presence detection » de la santé Platform,
  alerte dans la Vue RH quand la détection n'est pas active (raison précise).
- `leezr.test` (lecture seule) : installé **oui**, exécuté **non** (aucun planificateur local), actif **non**
  (jamais activée) → aucun incident historique créé.
- DEV / PROD : planificateur prévu côté serveur (ADR-739) — non vérifié (aucune connexion sans GO).

## 6. Recette navigateur (clone `leezr_audit_c31`, journaux `c31-*-log.json`, captures `captures-c31/`)
| Parcours | Résultat (effets croisés) |
|---|---|
| Détection avant | Vue RH : « ne s'exécute pas » ; santé : installé / non exécuté / non activé |
| Planificateur + détecteur (clone) | santé **active** ; arrêt simulé de 3 jours → « bloqué » → rattrapage 21→25 nov. → « active » |
| Absence annoncée | Bruno, jeudi : absence 8 h déclarée avant le créneau |
| Remplacement | Nadia remplace Bruno : **aucune** demande de sureffectif ; journée de Bruno « remplacé par Nadia », absence conservée ; couverture du jeudi : 4 → 5 (Nadia comptée, Bruno non) |
| Absence partielle | Léa : 3 h travaillées + 5 h « Congé maladie (partielle) » |
| Qualification manager | l'administrateur donne au rôle « Manager equipe » le profil « Qualification du temps manquant » par l'éditeur de rôles (droit obtenu : `presence_qualify`, pas `time_manage`) ; le manager voit « Qualifier » et qualifie le retard de Tom (« Justifié ») |
| Salarié (mobile) | Bob : « Ma journée » 3 h travaillées / 5 h à qualifier ; justification envoyée → « Justifié · décision attendue » |
| Correction tardive → pré-paie | Val : +1 h après validation → « À traiter » (journée) → période de décembre créée → onglet Régularisations : **Intégrer** → « Intégrée dans la période du 1 au 31 déc. » ; détail de décembre : 1 ajustement distinct ; journée : « Intégrée » ; feuille de Val : approuvée 480 min, inchangée |
| Détection après | planificateur arrêté → santé « non exécuté » (battement « dead ») alors que la société reste « active » sur sa dernière exécution : les trois niveaux se distinguent |
Aucune réponse 5xx ni erreur JavaScript.

## 7. Migration et `leezr.test`
Une migration additive (`2026_12_31_000005_c31_regularization_processing`) + `system:sync` (création de la
permission `workforce.presence_qualify`, attribuée à aucun rôle). Éprouvée sur clone de `leezr` : seule la table
`migrations` change (la table des régularisations est vide), 1 création par la synchronisation. **À appliquer sur
GO distinct.**
