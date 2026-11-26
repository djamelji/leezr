# Finalisation 2 de Workforce (ADR-908) — absences, justificatifs, C5, C6

## Étape 1 — intégration locale (GO du 2026-11-26) : faite
- **Préconditions** : aucun processus actif, cible `leezr`, exactement les 3 migrations 000009 à 000011 en attente, SQL additif (`--pretend`) et clés `SchemaGate` séparées par base.
- **Sauvegarde fraîche** : gzip vérifié, sha256, restaurée sur `leezr_restore_c23v` avec `CHECKSUM TABLE` identique sur **240/240** tables. La migration a été rejouée en montée, descente puis remontée sur cette restauration.
- **Application sur leezr** : 3 migrations DONE, 0 en attente.
  - Contrats, avenants, rôles, politiques, règles Market et données métier : empreintes identiques. Seules changent les tables ayant reçu des colonnes, dont les colonnes d'origine sont intactes ; les 4 nouvelles tables sont vides.
  - `system:sync --dry-run` : rien pour la finalisation, donc rien appliqué.
- **leezr.test en lecture seule** : schéma prêt (`acts`, `functions`, `forfaits`) ; 14 API et 28 écrans en 200, 0 écriture, 0 erreur.

## Étape 7 — notifications de présence
- **Constat** : le manager du clone avait `timesheet_approve`, sans `time_manage`, `timesheet_approve_team` ni `presence_qualify`. Il ne pouvait pas décider, donc l'alerte allait à la RH seule.
- **Correction** :
  - le notificateur reconnaît `presence_qualify`, comme la qualification ;
  - un responsable direct qui ne peut pas décider mais voit son équipe est **informé**, et la RH qui peut agir reste destinataire ;
  - un incident est toujours traitable.

## Étape 2 — types d'absence et circuit de justification (migration 000012, sur GO)
Voir la suite de ce document et `scenarios/`.
